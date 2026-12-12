<?php

declare(strict_types=1);

namespace MwCli\Command;

use DumpFileOutput;
use DumpOutput;
use MwCli\Command;
use MwCli\Runner;
use WikiExporter;

/**
 * Exports pages as a MediaWiki XML dump.
 */
class Export extends Command
{
    /**
     * Exports pages as a MediaWiki XML dump.
     *
     * Prints XML to stdout by default, or writes it to `--file`.
     *
     * ## OPTIONS
     *
     * [<title>...]
     * : Pages to export. Without titles, exports all pages.
     *
     * [--file=<path>]
     * : Write the XML dump to this file instead of stdout.
     *
     * [--full]
     * : Export all revisions of each page. Default: latest revision only.
     *
     * [--namespace=<namespace>]
     * : Export only pages in this namespace (ignored when titles are given).
     *
     * ## EXAMPLES
     *
     *     mw export Main_Page > dump.xml
     *     mw export --full --file=backup.xml
     *     mw export --namespace=Help --file=help.xml
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function __invoke(array $args, array $assocArgs): void
    {
        $namespaces = isset($assocArgs['namespace'])
            ? [$this->namespace((string) $assocArgs['namespace'])]
            : null;
        $file = isset($assocArgs['file']) ? (string) $assocArgs['file'] : null;
        if ($file !== null && !is_writable(is_file($file) ? $file : dirname($file))) {
            Runner::error("Can't write '$file'.");
        }
        $history = !empty($assocArgs['full']) ? WikiExporter::FULL : WikiExporter::CURRENT;
        $db = $this->services()->getConnectionProvider()->getReplicaDatabase();
        $exporter = $this->services()->getWikiExporterFactory()
            ->getWikiExporter($db, $history, WikiExporter::TEXT, $namespaces);
        $sink = $file !== null ? new DumpFileOutput($file) : new DumpOutput();
        $exporter->setOutputSink($sink);
        $exporter->openStream();
        $args ? $exporter->pagesByName($args) : $exporter->allPages();
        $exporter->closeStream();
        if ($file !== null) {
            Runner::success("Exported to '$file'.");
        }
    }
}
