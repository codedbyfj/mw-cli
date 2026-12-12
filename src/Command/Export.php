<?php

declare(strict_types=1);

namespace MwCli\Command;

use DumpFileOutput;
use DumpOutput;
use MwCli\Command;
use MwCli\Runner;
use stdClass;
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
     * : Export only pages in this namespace.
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
        $titles = $this->titles($args, $assocArgs);
        $file = isset($assocArgs['file']) ? (string) $assocArgs['file'] : null;
        $this->checkFile($file);
        $history = !empty($assocArgs['full']) ? WikiExporter::FULL : WikiExporter::CURRENT;
        $db = $this->services()->getConnectionProvider()->getReplicaDatabase();
        $exporter = $this->services()->getWikiExporterFactory()
            ->getWikiExporter($db, $history, WikiExporter::TEXT);
        $sink = $file !== null ? new DumpFileOutput($file) : new DumpOutput();
        $exporter->setOutputSink($sink);
        $exporter->openStream();
        $titles === null ? $exporter->allPages() : $exporter->pagesByName($titles);
        $exporter->closeStream();
        if ($file !== null) {
            Runner::success("Exported to '$file'.");
        }
    }

    /**
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     * @return list<string>|null
     */
    private function titles(array $args, array $assocArgs): ?array
    {
        if ($args && isset($assocArgs['namespace'])) {
            Runner::error('--namespace cannot be used with titles.');
        }
        if ($args) {
            return $this->existingTitles($args);
        }
        return isset($assocArgs['namespace'])
            ? $this->namespaceTitles((string) $assocArgs['namespace'])
            : null;
    }

    private function checkFile(?string $file): void
    {
        if ($file === null) {
            return;
        }
        $directory = is_file($file) ? $file : dirname($file);
        if (is_dir($file) || !is_writable($directory)) {
            Runner::error("Can't write '$file'.");
        }
    }

    /**
     * @return list<string>
     */
    private function namespaceTitles(string $name): array
    {
        $namespace = $this->namespace($name);
        $db = $this->services()->getConnectionProvider()->getReplicaDatabase();
        $rows = $db->newSelectQueryBuilder()
            ->select(['page_namespace', 'page_title'])
            ->from('page')
            ->where(['page_namespace' => $namespace])
            ->orderBy(['page_title'])
            ->caller(__METHOD__)
            ->fetchResultSet();
        $factory = $this->services()->getTitleFactory();
        $titles = [];
        foreach ($rows as $row) {
            /** @var stdClass $row */
            $titles[] = $factory->makeTitle((int) $row->page_namespace, $row->page_title)
                ->getPrefixedText();
        }
        return $titles;
    }

    /**
     * @param string[] $names
     * @return list<string>
     */
    private function existingTitles(array $names): array
    {
        $titles = [];
        foreach ($names as $name) {
            $title = $this->services()->getTitleFactory()->newFromText($name);
            if ($title === null || !$title->canExist()) {
                Runner::error("Invalid title '$name'.");
            }
            $prefixed = $title->getPrefixedText();
            if (!$title->exists()) {
                Runner::error("Page '$prefixed' doesn't exist.");
            }
            $titles[$prefixed] = $prefixed;
        }
        return array_values($titles);
    }
}
