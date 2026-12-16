<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;
use MwCli\Runner;

/**
 * Manages Cargo tables.
 */
class Cargo extends Command
{
    /**
     * Recreates a Cargo table from its template.
     *
     * Runs Cargo's cargoRecreateData.php for one table. For its other options, run
     * `mw maint Cargo:cargoRecreateData`.
     *
     * ## OPTIONS
     *
     * <table>
     * : Name of the Cargo table to recreate.
     *
     * [--replacement]
     * : Build a replacement table while keeping the current table available.
     *
     * ## EXAMPLES
     *
     *     mw cargo recreate Books
     *     mw cargo recreate Books --replacement
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function recreate(array $args, array $assocArgs): void
    {
        if (!$this->services()->getExtensionRegistry()->isLoaded('Cargo')) {
            Runner::error('mw cargo recreate needs the Cargo extension.');
        }
        $this->failIfReadOnly();
        $table = trim($args[0]);
        if ($table === '') {
            Runner::error('Table name cannot be empty.');
        }
        $flags = ["--table=$table"];
        empty($assocArgs['replacement']) || $flags[] = '--replacement';

        $this->maintenance(['Cargo:cargoRecreateData', ...$flags]);
        Runner::success("Recreated Cargo table '$table'.");
    }
}
