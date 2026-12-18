<?php

declare(strict_types=1);

namespace MwCli\Command;

use ImportStreamSource;
use MediaWiki\Permissions\UltimateAuthority;
use MwCli\Command;
use MwCli\Runner;
use Throwable;

/**
 * Imports pages from a MediaWiki XML dump.
 */
class Import extends Command
{
    /**
     * Imports pages from a MediaWiki XML dump.
     *
     * Reads from `<file>`, or from stdin when `-` is passed.
     *
     * ## OPTIONS
     *
     * <file>
     * : XML dump file to import, or `-` to read from stdin.
     *
     * [--username-prefix=<prefix>]
     * : Prefix for imported usernames. Default: imported.
     *
     * [--local-users]
     * : Match imported usernames to local accounts instead of prefixing them.
     *
     * [--rootpage=<title>]
     * : Import pages as subpages of this page.
     *
     * ## EXAMPLES
     *
     *     mw import dump.xml
     *     mw import - < dump.xml
     *     mw import dump.xml --rootpage=Archive --username-prefix=old
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function __invoke(array $args, array $assocArgs): void
    {
        $path = $args[0] === '-' ? 'php://stdin' : $args[0];
        $source = ImportStreamSource::newFromFile($path);
        if (!$source->isOK()) {
            Runner::error($this->statusText($source));
        }
        $performer = $this->performer();
        $authority = $this->cli->flag('user') === null
            ? new UltimateAuthority($performer)
            : $performer;
        $importer = $this->services()->getWikiImporterFactory()
            ->getWikiImporter($source->value, $authority);
        $prefix = (string) ($assocArgs['username-prefix'] ?? 'imported');
        $importer->setUsernamePrefix($prefix, !empty($assocArgs['local-users']));
        if (isset($assocArgs['rootpage'])) {
            $status = $importer->setTargetRootPage((string) $assocArgs['rootpage']);
            if (!$status->isOK()) {
                Runner::error($this->statusText($status));
            }
        }
        $importer->setNoticeCallback(
            /** @param list<float|int|string|\Wikimedia\Message\MessageParam
             *     |\Wikimedia\Message\MessageSpecifier> $params */
            static function (string $message, array $params): void {
                Runner::warning(wfMessage($message, ...$params)->text());
            }
        );
        try {
            $importer->doImport();
        } catch (Throwable $exception) {
            Runner::error($exception->getMessage());
        }
        Runner::success("Imported '{$args[0]}'.");
    }
}
