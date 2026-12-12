<?php

declare(strict_types=1);

namespace MwCli\Command;

use ImportStreamSource;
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
     * [--no-local-users]
     * : Prefix all usernames instead of matching local accounts.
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
        $importer = $this->services()->getWikiImporterFactory()
            ->getWikiImporter($source->value, $this->performer());
        if (isset($assocArgs['username-prefix']) || !empty($assocArgs['no-local-users'])) {
            $prefix = (string) ($assocArgs['username-prefix'] ?? 'imported');
            $importer->setUsernamePrefix($prefix, empty($assocArgs['no-local-users']));
        }
        if (isset($assocArgs['rootpage'])) {
            $status = $importer->setTargetRootPage((string) $assocArgs['rootpage']);
            if (!$status->isOK()) {
                Runner::error($this->statusText($status));
            }
        }
        try {
            $importer->doImport();
        } catch (Throwable $exception) {
            Runner::error($exception->getMessage());
        }
        Runner::success("Imported '{$args[0]}'.");
    }
}
