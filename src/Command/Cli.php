<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;
use MwCli\Formatter;
use MwCli\PharUpdater;
use MwCli\Runner;
use Phar;

/**
 * Shows information about mw itself and updates the phar archive.
 */
class Cli extends Command
{
    public const NEEDS_WIKI = false;

    /**
     * Prints the mw version.
     *
     * ## EXAMPLES
     *
     *     mw cli version
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function version(array $args, array $assocArgs): void
    {
        Runner::line('mw ' . Runner::VERSION);
    }

    /**
     * Shows the PHP binary, mw version and config files in use.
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
     *     mw cli info --format=json
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function info(array $args, array $assocArgs): void
    {
        Formatter::item([
            'os' => php_uname('s') . ' ' . php_uname('r'),
            'php_binary' => PHP_BINARY,
            'php_version' => PHP_VERSION,
            'mw_cli_dir' => Phar::running(false) ?: dirname(__DIR__, 2),
            'mw_cli_version' => Runner::VERSION,
            'config_files' => implode(', ', $this->cli->configFiles()),
        ], $assocArgs);
    }

    /**
     * Updates the mw phar archive to the latest release.
     *
     * Updates to the newest release when no version flag is given.
     *
     * ## OPTIONS
     *
     * [--patch]
     * : Limit updates to patch releases within the current minor version.
     *
     * [--minor]
     * : Limit updates to minor releases within the current major version.
     *
     * [--major]
     * : Limit updates to newer major releases.
     *
     * [--yes]
     * : Update without asking.
     *
     * ## EXAMPLES
     *
     *     mw cli update
     *     mw cli update --patch
     *     mw cli update --minor --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function update(array $args, array $assocArgs): void
    {
        $pharPath = Phar::running(false);
        if ($pharPath === '') {
            Runner::error('mw cli update only works when running from a phar archive.');
        }
        (new PharUpdater())->update($pharPath, $assocArgs);
    }
}
