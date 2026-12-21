<?php

declare(strict_types=1);

namespace MwCli\Command;

use CargoUtils;
use MwCli\Command;
use MwCli\Runner;

/**
 * Manages Cargo tables.
 */
class Cargo extends Command
{
    /**
     * Recreates a Cargo table, or every Cargo table, from the pages that store data in it.
     *
     * Runs Cargo's cargoRecreateData.php, which drops the table, creates it again from the
     * template that declares it and parses every page that calls the template. Without a table, it
     * asks first. For the script's other options, run `mw maint Cargo:cargoRecreateData`.
     *
     * ## OPTIONS
     *
     * [<table>]
     * : The Cargo table. Without it, every Cargo table.
     *
     * [--yes]
     * : Recreate every table without asking.
     *
     * ## EXAMPLES
     *
     *     mw cargo recreate Books
     *     mw cargo recreate --yes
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
        $table = $args[0] ?? null;
        // The script skips a table that no template declares and still exits with 0.
        $table === null || CargoUtils::getTemplateIDForDBTable($table) !== null
            || Runner::error("No template declares the Cargo table '$table'.");
        // The script also exits with 0 when it can't recreate a table: it prints "Error:" and goes
        // on with the next one. A replacement table that wasn't switched in is the one such error
        // mw can see before it starts. The script skips tables that no template declares, such as
        // _pageData, so mw doesn't check them either.
        foreach ($table === null ? CargoUtils::getTables() : [$table] as $name) {
            $replaced = CargoUtils::getTemplateIDForDBTable($name) !== null
                && CargoUtils::tableFullyExists("{$name}__NEXT");
            $replaced && Runner::error(
                "The Cargo table '$name' has a replacement table that wasn't switched in. "
                . 'Switch it in or delete it first.'
            );
        }
        $table === null && Runner::confirm('Recreate every Cargo table?', $assocArgs);

        $flags = $table === null ? [] : ["--table=$table"];
        $this->maintenance(['Cargo:cargoRecreateData', ...$flags]);
        Runner::success(
            $table === null ? 'Recreated every Cargo table.' : "Recreated the Cargo table '$table'."
        );
    }
}
