<?php

declare(strict_types=1);

namespace MwCli\Command;

use ImportStreamSource;
use MediaWiki\Permissions\Authority;
use MediaWiki\Permissions\UltimateAuthority;
use MwCli\Command;
use MwCli\Runner;
use StatusValue;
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
     * Without --user, pages are imported whatever the user's rights, interface pages such as
     * MediaWiki:Common.js included. With --user, pages the user can't edit are skipped; the
     * import right isn't checked. If the import fails partway, the revisions before the error
     * stay imported. Revisions that already exist are skipped. Imported pages don't show up in
     * recent changes, and the page counts aren't updated; `mw maint rebuildrecentchanges` and
     * `mw maint initSiteStats --update` do that.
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
        $this->checkInput($args[0]);
        $path = $args[0] === '-' ? 'php://stdin' : $args[0];
        $source = ImportStreamSource::newFromFile($path);
        if (!$source->isOK()) {
            Runner::error($this->statusText($source));
        }
        $importer = $this->services()->getWikiImporterFactory()
            ->getWikiImporter($source->value, $this->authority());
        $prefix = (string) ($assocArgs['username-prefix'] ?? 'imported');
        $importer->setUsernamePrefix($prefix, !empty($assocArgs['local-users']));
        if (isset($assocArgs['rootpage'])) {
            $status = $importer->setTargetRootPage((string) $assocArgs['rootpage']);
            if (!$status->isOK()) {
                Runner::error($this->statusText($status));
            }
        }
        // Pages skipped for missing rights or a bad title only come out as notices.
        $importer->setNoticeCallback(
            /** @param list<float|int|string|\Wikimedia\Message\MessageParam
             *     |\Wikimedia\Message\MessageSpecifier> $params */
            function (string $message, array $params): void {
                Runner::warning($this->statusText(StatusValue::newFatal($message, ...$params)));
            }
        );
        // Both callbacks wrap the importer's own, which do the actual work: writing a revision,
        // and the updates after a page (statistics, links). A revision that already exists isn't
        // written, so a page counts only if at least one of its revisions was (4th argument).
        $pages = 0;
        $revisions = 0;
        $importRevision = null;
        $importRevision = $importer->setRevisionCallback(
            static function (mixed ...$revision) use (&$importRevision, &$revisions): bool {
                $imported = is_callable($importRevision) && $importRevision(...$revision);
                $revisions += $imported ? 1 : 0;
                return $imported;
            }
        );
        $finishPage = null;
        $finishPage = $importer->setPageOutCallback(
            static function (mixed ...$page) use (&$finishPage, &$pages): void {
                $pages += $page[3] > 0 ? 1 : 0;
                is_callable($finishPage) && $finishPage(...$page);
            }
        );
        // XML errors are collected instead of printed as PHP warnings. A dump that is cut off
        // between two elements just ends the importer's loop, so the error is checked after it.
        libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $importer->doImport();
            $failure = self::xmlError();
        } catch (Throwable $exception) {
            $failure = self::xmlError() ?? $exception->getMessage();
        }
        $failure === null || Runner::error(self::failure($failure, $revisions));
        Runner::success('Imported ' . self::plural($pages, 'page') . " from '{$args[0]}'.");
    }

    private function checkInput(string $file): void
    {
        $this->failIfReadOnly();
        // Reading a terminal would wait for typed input that is never a dump.
        if ($file === '-' && stream_isatty(STDIN)) {
            Runner::error('The dump is read from stdin. Pipe it in, or name a file.');
        }
    }

    /**
     * Without --user, the import skips the rights checks, as importDump.php does.
     */
    private function authority(): Authority
    {
        $performer = $this->performer();
        return $this->cli->flag('user') === null ? new UltimateAuthority($performer) : $performer;
    }

    /**
     * The fatal XML error of the dump's own reader, which says more than the exception it leads
     * to ("Data must be loaded before reading"). Recoverable errors don't stop the reader, and
     * hooks may parse other XML in the meantime, so only the reader's fatal error counts.
     */
    private static function xmlError(): ?string
    {
        foreach (libxml_get_errors() as $error) {
            if (
                $error->level === LIBXML_ERR_FATAL
                && str_starts_with((string) $error->file, 'uploadsource://')
            ) {
                return "XML error at line $error->line: $error->message";
            }
        }
        return null;
    }

    /**
     * The error, with how many revisions were already imported. MediaWiki checks only that the
     * XML is well-formed before it writes (and not even that for a pipe), so a bad revision can
     * stop the import after earlier ones.
     */
    private static function failure(string $message, int $revisions): string
    {
        $message = rtrim($message);
        preg_match('/[.!?]$/', $message) || $message .= '.';
        return $revisions > 0
            ? "$message Imported " . self::plural($revisions, 'revision') . ' before the error.'
            : $message;
    }
}
