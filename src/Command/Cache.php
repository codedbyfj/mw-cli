<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\MainConfigNames;
use MwCli\Command;
use MwCli\Runner;
use Wikimedia\ObjectCache\APCUBagOStuff;

/**
 * Flushes MediaWiki's caches.
 */
class Cache extends Command
{
    /**
     * Makes the parser cache and the message cache out of date.
     *
     * Touches the settings file, usually LocalSettings.php. With
     * $wgInvalidateCacheOnLocalSettingsChange (the default), that makes MediaWiki parse every page
     * again and renew its file cache, whichever store holds the parser cache. Every wiki that
     * loads the same settings file is affected; web servers with a settings file of their own
     * aren't. The message cache is made out of date through the main cache, which the command
     * line can't reach if it is APCu.
     *
     * Nothing is deleted: other cache entries stay until they expire, and sessions and the main
     * stash, such as edits in progress and chunked uploads, stay as they are. A CDN or proxy in
     * front of the wiki keeps its copies of pages until they expire.
     *
     * ## EXAMPLES
     *
     *     mw cache flush
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function flush(array $args, array $assocArgs): void
    {
        // Caches are made out of date, never deleted: the database store also holds the main
        // stash (edits in progress, chunked uploads) and often the sessions.
        $config = $this->services()->getMainConfig();
        $file = MW_CONFIG_FILE;
        $epoch = (bool) $config->get(MainConfigNames::InvalidateCacheOnLocalSettingsChange);
        // The first write, so a failure leaves everything as it was. touch() would create a
        // missing file.
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
        !$epoch || (is_file($file) && @touch($file)) || Runner::error("Can't touch '$file'.");

        // The main cache as the web server picks it, like ObjectCacheFactory::getAnythingId():
        // CACHE_ANYTHING is the first of these types that is set. APCu belongs to the web server,
        // so the command line can't reach it; getAnythingId() skips it there.
        $types = [
            $config->get(MainConfigNames::MainCacheType),
            $config->get(MainConfigNames::MessageCacheType),
            $config->get(MainConfigNames::ParserCacheType),
        ];
        $set = array_diff($types, [CACHE_NONE, CACHE_ANYTHING]);
        $main = $types[0] === CACHE_ANYTHING ? (reset($set) ?: CACHE_DB) : $types[0];
        $class = $config->get(MainConfigNames::ObjectCaches)[$main]['class'] ?? '';
        $apcu = $main === CACHE_ACCEL || is_a($class, APCUBagOStuff::class, true);
        // clear() makes the message texts out of date through check keys in the main cache.
        $apcu || $this->services()->getMessageCache()->clear();

        $off = '$wgInvalidateCacheOnLocalSettingsChange is off, so the parser cache stays.';
        $epoch || Runner::warning($off);
        $apcu && Runner::warning('The main cache is APCu, so the message cache stays.');
        $epoch || !$apcu || Runner::error('The cache could not be flushed.');
        Runner::success('The cache was flushed.');
    }
}
