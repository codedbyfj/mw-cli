<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;
use MwCli\Format;
use MwCli\Formatter;
use MwCli\Package as PackageManager;
use MwCli\Runner;

/**
 * Manages command packages: Composer packages that add commands to mw.
 *
 * They are installed into ~/.mw/packages/, or into the directory that MW_CLI_PACKAGES_DIR names.
 */
class Package extends Command
{
    public const NEEDS_WIKI = false;
    public const NAMES = ['isInstalled' => 'is-installed'];

    private const LIST_FIELDS = ['name', 'authors', 'version', 'update', 'update_version'];

    /**
     * Shows one installed command package.
     *
     * ## OPTIONS
     *
     * <package>
     * : Package name (vendor/name).
     *
     * [--format=<format>]
     * : table, json, csv or yaml.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: name, authors, version, update, update_version,
     * description, commands.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * [--skip-update-check]
     * : Don't ask the package's repository for a newer version.
     *
     * ## EXAMPLES
     *
     *     mw package get vendor/mw-cli-hello
     *     mw package get vendor/mw-cli-hello --field=version
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function get(array $args, array $assocArgs): void
    {
        $checkUpdates = self::checksUpdates($assocArgs, PackageManager::FIELDS);
        $row = PackageManager::get($this->cli->packagesDir(), $args[0], $checkUpdates);
        Formatter::item($row, $assocArgs);
    }

    /**
     * Installs a command package.
     *
     * A name that Packagist doesn't know is looked up as vendor/name on GitHub, then on GitLab.
     * A package from a git repository, a .zip file or a directory is installed with its newest
     * version, development versions included. Composer has to be installed, and the plugins a
     * package depends on don't run.
     *
     * ## OPTIONS
     *
     * <package>
     * : Package name (vendor/name[:version]), git URL, .zip file or URL, or the path of a local
     * package directory starting with /, ./ or ../.
     *
     * ## EXAMPLES
     *
     *     mw package install vendor/mw-cli-hello
     *     mw package install vendor/mw-cli-hello:^1.0
     *     mw package install https://git.example.org/vendor/mw-cli-hello.git
     *     mw package install ~/Downloads/mw-cli-hello.zip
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
     * Exits with 0 if the package is installed and 1 if not, without output, for scripts.
     *
     * ## OPTIONS
     *
     * <package>
     * : Package name (vendor/name).
     *
     * ## EXAMPLES
     *
     *     mw package is-installed vendor/mw-cli-hello && echo 'Installed'
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function isInstalled(array $args, array $assocArgs): void
    {
        PackageManager::isInstalled($this->cli->packagesDir(), $args[0]) || Runner::error('');
    }

    /**
     * Lists the installed command packages, without their dependencies.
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
     * : Comma-separated fields to show: name, authors, version, update, update_version,
     * description, commands. Default: name, authors, version, update, update_version.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * [--skip-update-check]
     * : Don't ask the packages' repositories for newer versions.
     *
     * ## EXAMPLES
     *
     *     mw package list
     *     mw package list --fields=name,commands --skip-update-check
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $checkUpdates = self::checksUpdates($assocArgs, self::LIST_FIELDS);
        $rows = PackageManager::rows($this->cli->packagesDir(), $checkUpdates);
        $limit = $this->limit($assocArgs);
        if ($limit !== null) {
            $rows = array_slice($rows, 0, $limit);
        }
        Formatter::items($rows, $assocArgs, self::LIST_FIELDS);
    }

    /**
     * Prints the packages directory, or the directory of an installed package.
     *
     * ## OPTIONS
     *
     * [<package>]
     * : Package name (vendor/name).
     *
     * ## EXAMPLES
     *
     *     mw package path
     *     mw package path vendor/mw-cli-hello
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function path(array $args, array $assocArgs): void
    {
        Runner::line(PackageManager::path($this->cli->packagesDir(), $args[0] ?? null));
    }

    /**
     * Uninstalls a command package.
     *
     * ## OPTIONS
     *
     * <package>
     * : Package name (vendor/name).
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

    /**
     * Updates installed command packages within the versions they were installed with.
     *
     * Composer doesn't notice changed files in a directory or .zip file a package was
     * installed from; install the package again to get them.
     *
     * ## OPTIONS
     *
     * [<package>...]
     * : Package names (vendor/name). Default: all packages.
     *
     * ## EXAMPLES
     *
     *     mw package update
     *     mw package update vendor/mw-cli-hello
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function update(array $args, array $assocArgs): void
    {
        PackageManager::update($this->cli->packagesDir(), array_values($args));
        if (!$args) {
            Runner::success('Updated all packages.');
        }
        foreach ($args as $name) {
            Runner::success("Updated package '$name'.");
        }
    }

    /**
     * Whether to ask Composer for updates, which takes the network: only when an update field
     * is shown.
     *
     * @param array<string,string|bool> $assocArgs
     * @param list<string> $defaultFields
     */
    private static function checksUpdates(array $assocArgs, array $defaultFields): bool
    {
        $format = Format::fromOption($assocArgs);
        $noUpdates = in_array($format, [Format::Count, Format::Ids], true);
        if (!empty($assocArgs['skip-update-check']) || $noUpdates) {
            return false;
        }
        $fields = $assocArgs['field'] ?? $assocArgs['fields'] ?? implode(',', $defaultFields);
        return (bool) preg_match('/(^|,)\s*update(_version)?\s*(,|$)/', (string) $fields);
    }
}
