<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;
use MwCli\Formatter;
use MwCli\Package as PackageManager;
use MwCli\Runner;

/**
 * Installs, lists and uninstalls command packages.
 */
class Package extends Command
{
    public const NEEDS_WIKI = false;

    /**
     * Installs a command package into ~/.mw/packages/.
     *
     * ## OPTIONS
     *
     * <package>
     * : Composer package name (vendor/name[:version]), or the path of a local package directory
     * starting with /, ./ or ../.
     *
     * ## EXAMPLES
     *
     *     mw package install vendor/mw-cli-hello
     *     mw package install ./my-package
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function install(array $args, array $assocArgs): void
    {
        $installed = PackageManager::install($this->cli->packagesDir(), $args[0]);
        $commands = $installed['commands']
            ? ' (commands: ' . implode(', ', $installed['commands']) . ')'
            : '';
        Runner::success("Installed package '{$installed['name']}'$commands.");
    }

    /**
     * Lists installed command packages.
     *
     * ## OPTIONS
     *
     * [--limit=<n>]
     * : List at most this many packages.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: name, version, commands.
     * Default: name, version, commands.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw package list
     *     mw package list --format=json
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $rows = PackageManager::list($this->cli->packagesDir());
        $limit = $this->limit($assocArgs);
        if ($limit !== null) {
            $rows = array_slice($rows, 0, $limit);
        }
        Formatter::items($rows, $assocArgs, ['name', 'version', 'commands']);
    }

    /**
     * Uninstalls a command package from ~/.mw/packages/.
     *
     * ## OPTIONS
     *
     * <package>
     * : Composer package name (vendor/name).
     *
     * ## EXAMPLES
     *
     *     mw package uninstall vendor/mw-cli-hello
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function uninstall(array $args, array $assocArgs): void
    {
        PackageManager::uninstall($this->cli->packagesDir(), $args[0]);
        Runner::success("Uninstalled package '{$args[0]}'.");
    }
}
