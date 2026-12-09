<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\MainConfigNames;
use MediaWiki\SiteStats\SiteStats;
use MediaWiki\SiteStats\SiteStatsInit;
use MwCli\Command;
use MwCli\Formatter;
use MwCli\Runner;

/**
 * Shows information and statistics about the wiki, and switches it to read-only.
 */
class Site extends Command
{
    public const GROUPS = ['read-only' => 'Switches the read-only mode of the wiki, and shows it.'];
    public const NAMES = [
        'readOnlyActivate' => 'read-only activate',
        'readOnlyDeactivate' => 'read-only deactivate',
        'readOnlyIsActive' => 'read-only is-active',
        'readOnlyStatus' => 'read-only status',
    ];

    /**
     * Shows the wiki's name, MediaWiki version, server, install path, database type and language.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : table, json, csv or yaml.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw site info
     *     mw @prod site info --field=version
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function info(array $args, array $assocArgs): void
    {
        $config = $this->services()->getMainConfig();
        Formatter::item([
            'name' => $config->get(MainConfigNames::Sitename),
            'version' => MW_VERSION,
            'server' => $config->get(MainConfigNames::Server),
            'path' => $this->cli->wikiPath(),
            'database' => $config->get(MainConfigNames::DBtype),
            'language' => $config->get(MainConfigNames::LanguageCode),
        ], $assocArgs);
    }

    /**
     * Shows how many pages, articles, edits, files and users the wiki has.
     *
     * $wgArticleCountMethod decides which pages are articles. activeusers is the number of users,
     * not counting bots, who made changes in the last $wgActiveUserDays days; MediaWiki updates it
     * only from time to time. The other counts can drift after imports or direct database changes.
     *
     * ## OPTIONS
     *
     * [--rebuild]
     * : Counts everything again and saves the result before showing it.
     *
     * [--format=<format>]
     * : table, json, csv or yaml.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw site stats
     *     mw site stats --field=articles
     *     mw site stats --rebuild
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function stats(array $args, array $assocArgs): void
    {
        if (!empty($assocArgs['rebuild'])) {
            SiteStatsInit::doAllAndCommit(false, ['activeUsers' => true]);
        }
        Formatter::item([
            'pages' => SiteStats::pages(),
            'articles' => SiteStats::articles(),
            'edits' => SiteStats::edits(),
            'images' => SiteStats::images(),
            'users' => SiteStats::users(),
            'activeusers' => SiteStats::activeUsers(),
        ], $assocArgs);
    }

    /**
     * Makes the wiki read-only.
     *
     * Writes the reason to $wgReadOnlyFile. Visitors can still read, but nobody can edit, and
     * MediaWiki shows the reason on edit pages.
     *
     * ## OPTIONS
     *
     * [--reason=<reason>]
     * : Shown to people who try to edit. Default: The wiki is in read-only mode for maintenance.
     *
     * [--force]
     * : Replace the reason if the wiki is read-only already.
     *
     * ## EXAMPLES
     *
     *     mw site read-only activate --reason='Upgrading to MediaWiki 1.47'
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function readOnlyActivate(array $args, array $assocArgs): void
    {
        $this->failIfReadOnlyInSettings();
        $file = $this->readOnlyFile();
        $default = 'The wiki is in read-only mode for maintenance.';
        $reason = trim((string) ($assocArgs['reason'] ?? $default));
        // MediaWiki ignores an empty file.
        $reason !== '' || Runner::error('--reason needs a value.');
        if (self::fileReadOnly($file) && empty($assocArgs['force'])) {
            Runner::error('The wiki is read-only already. Use --force to replace the reason.');
        }
        // A new file with a random name, opened with x (fails on any existing file or symlink)
        // and written through the handle, so nothing the web server user plants in the upload
        // directory is followed. The umask makes it readable for the web server; the rename means
        // a request never sees a half-written file. One line each, as the tests run as root.
        $temp = dirname($file) . '/mw-cli-' . bin2hex(random_bytes(8));
        $umask = umask(0022);
        $handle = @fopen($temp, 'x');
        umask($umask);
        $written = $handle !== false && fwrite($handle, $reason) === strlen($reason);
        $closed = $handle !== false && fclose($handle);
        $moved = $written && $closed && rename($temp, $file);
        $moved || $handle === false || @unlink($temp);
        $moved || Runner::error("Can't write '$file'.");
        Runner::success('Activated read-only mode.');
    }

    /**
     * Makes the wiki editable again.
     *
     * Deletes $wgReadOnlyFile. A $wgReadOnly in LocalSettings.php can only be removed there.
     *
     * ## EXAMPLES
     *
     *     mw site read-only deactivate
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function readOnlyDeactivate(array $args, array $assocArgs): void
    {
        $this->failIfReadOnlyInSettings();
        $file = $this->readOnlyFile();
        $message = 'The wiki isn\'t read-only through $wgReadOnlyFile.';
        self::fileReadOnly($file) || Runner::error($message);
        @unlink($file) || Runner::error("Can't delete '$file'.");
        Runner::success('Deactivated read-only mode.');
    }

    /**
     * Shows whether the wiki is read-only, and why.
     *
     * ## EXAMPLES
     *
     *     mw site read-only status
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function readOnlyStatus(array $args, array $assocArgs): void
    {
        $reason = $this->readOnlyReason();
        $message = $reason === null ? "The wiki isn't read-only." : self::readOnlyMessage($reason);
        Runner::line($message);
    }

    /**
     * Exits with 0 if the wiki is read-only and 1 if not, without output, for scripts.
     *
     * ## EXAMPLES
     *
     *     mw site read-only is-active && echo 'Read-only'
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function readOnlyIsActive(array $args, array $assocArgs): void
    {
        $this->readOnlyReason() !== null || Runner::error('');
    }

    /**
     * Why the wiki is read-only, or null if it isn't: $wgReadOnly, $wgReadOnlyFile, or the
     * database, as for every edit.
     */
    private function readOnlyReason(): ?string
    {
        $reason = $this->services()->getReadOnlyMode()->getReason();
        return $reason === false ? null : (string) $reason;
    }

    /**
     * Whether $wgReadOnlyFile makes the wiki read-only: it exists and isn't empty, as MediaWiki
     * checks it, so it counts even if this user can't read it. Only called once $wgReadOnly is
     * known to be unset.
     */
    private static function fileReadOnly(string $file): bool
    {
        return is_file($file) && filesize($file) > 0;
    }

    /**
     * Fails if LocalSettings.php sets $wgReadOnly: any value, even false, wins over the file, and
     * mw can't change it.
     */
    private function failIfReadOnlyInSettings(): void
    {
        $setting = $this->services()->getMainConfig()->get(MainConfigNames::ReadOnly);
        $message = '$wgReadOnly in LocalSettings.php decides whether the wiki is read-only.';
        $setting === null || Runner::error($message);
    }

    /**
     * MediaWiki fills in "$wgUploadDirectory/lock_yBgMBwiR" if LocalSettings.php leaves it out.
     * Taken as it is, like MediaWiki's own check in this process, so status and edits agree.
     */
    private function readOnlyFile(): string
    {
        return (string) $this->services()->getMainConfig()->get(MainConfigNames::ReadOnlyFile);
    }
}
