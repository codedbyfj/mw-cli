<?php

declare(strict_types=1);

namespace MwCli;

use Throwable;

/**
 * Manages third-party command packages installed under ~/.mw/packages/.
 */
final class Package
{
    /**
     * Loads the package autoloader (if present) and returns registered command classes.
     *
     * @return array<string,class-string<Command>>
     */
    public static function commands(string $dir): array
    {
        $autoload = "$dir/vendor/autoload.php";
        try {
            is_file($autoload) && require_once $autoload;
        } catch (Throwable $exception) {
            $reason = rtrim($exception->getMessage(), '.');
            Runner::warning("Packages are skipped: $reason.");
            return [];
        }
        $commands = [];
        foreach (self::installed($dir) as $pkg) {
            foreach ($pkg['commands'] as $name => $class) {
                // Loading the class runs before MediaWiki is loaded, so a class that implements
                // one of MediaWiki's interfaces fails here. That only skips its own command.
                try {
                    if (is_subclass_of($class, Command::class)) {
                        $commands[$name] = $class;
                    }
                } catch (Throwable $exception) {
                    $reason = rtrim($exception->getMessage(), '.');
                    Runner::warning("Package command '$name' is skipped: $reason.");
                }
            }
        }
        return $commands;
    }

    /**
     * Lists top-level installed packages with their version and registered command names.
     *
     * @return list<array{name: string, version: string, commands: string}>
     */
    public static function list(string $dir): array
    {
        $required = self::required("$dir/composer.json");
        $rows = [];
        foreach (self::installed($dir) as $pkg) {
            if (!array_key_exists(strtolower($pkg['name']), $required)) {
                continue;
            }
            $rows[] = [
                'name' => $pkg['name'],
                'version' => $pkg['version'],
                'commands' => implode(', ', array_keys($pkg['commands'])),
            ];
        }
        return $rows;
    }

    /**
     * Installs a Composer package (vendor/name[:constraint] or a local directory path).
     *
     * @return array{name: string, commands: string[]}
     */
    public static function install(string $dir, string $target): array
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            Runner::error("Can't create package directory '$dir'.");
        }
        $composerFile = "$dir/composer.json";
        if (!is_file($composerFile)) {
            self::writeJson($composerFile, ['repositories' => []]);
        }
        $manifest = (string) file_get_contents($composerFile);
        $lock = null;
        try {
            [$requirement, $name, $isPath] = self::prepareTarget($composerFile, $target);
            // Composer keeps an installed path package even when its files changed, so a
            // reinstall from a path removes it first, if the lock file allows a rollback.
            $reinstall = $isPath
                && array_key_exists($name, self::required($composerFile))
                && is_file("$dir/composer.lock");
            $lock = $reinstall ? (string) file_get_contents("$dir/composer.lock") : null;
            $reinstall && self::runComposer($dir, ['remove', '--', $name]);
            self::runComposer($dir, ['require', '--', $requirement]);
        } catch (ExitException $exception) {
            self::rollBack($dir, $manifest, $lock);
            throw $exception;
        }
        $commands = [];
        foreach (self::installed($dir) as $pkg) {
            if (strtolower($pkg['name']) === $name) {
                $commands = array_keys($pkg['commands']);
                break;
            }
        }
        return ['name' => $name, 'commands' => $commands];
    }

    /**
     * Composer undoes a failed require, but not the path repository added for it, and not the
     * removal before a reinstall. The removed package is installed again from its directory,
     * so from the files there now: a reinstall from the same directory gets the changed files
     * back, without the requirements they added.
     */
    private static function rollBack(string $dir, string $manifest, ?string $lock): void
    {
        file_put_contents("$dir/composer.json", $manifest);
        if ($lock === null) {
            return;
        }
        file_put_contents("$dir/composer.lock", $lock);
        try {
            self::runComposer($dir, ['install']);
        } catch (ExitException) {
            Runner::warning("Couldn't restore the installed packages.");
        }
    }

    /**
     * Uninstalls an installed package by name.
     */
    public static function uninstall(string $dir, string $name): void
    {
        $name = strtolower($name);
        $composerFile = "$dir/composer.json";
        if (!array_key_exists($name, self::required($composerFile))) {
            Runner::error("Package '$name' is not installed.");
        }
        self::runComposer($dir, ['remove', '--', $name]);
        self::prunePathRepo($composerFile, $name);
    }

    /**
     * The package name in a directory's composer.json. Composer compares package names in lower
     * case, so this class keeps them in lower case too.
     */
    private static function nameAt(string $dir): string
    {
        $name = self::readJson("$dir/composer.json")['name'] ?? '';
        return is_string($name) ? strtolower($name) : '';
    }

    /**
     * @return array<string,mixed> Required packages by lower-case name.
     */
    private static function required(string $composerFile): array
    {
        $manifest = self::readJson($composerFile);
        $required = is_array($manifest['require'] ?? null) ? $manifest['require'] : [];
        return array_change_key_case($required);
    }

    /**
     * @return list<array{name: string, version: string, commands: array<string,string>}>
     */
    private static function installed(string $dir): array
    {
        $data = self::readJson("$dir/vendor/composer/installed.json");
        $packages = is_array($data['packages'] ?? null) ? $data['packages'] : [];
        $out = [];
        foreach ($packages as $pkg) {
            if (!is_array($pkg) || !is_string($pkg['name'] ?? null)) {
                continue;
            }
            $extra = is_array($pkg['extra']['mw-cli']['commands'] ?? null)
                ? $pkg['extra']['mw-cli']['commands']
                : [];
            $commands = [];
            foreach ($extra as $cmd => $class) {
                if (is_string($cmd) && is_string($class)) {
                    $commands[$cmd] = $class;
                }
            }
            $out[] = [
                'name' => $pkg['name'],
                'version' => is_string($pkg['version'] ?? null) ? $pkg['version'] : '',
                'commands' => $commands,
            ];
        }
        return $out;
    }

    /**
     * The requirement for Composer, the package name, and whether the target is a path.
     *
     * @return array{0: string, 1: string, 2: bool}
     */
    private static function prepareTarget(string $composerFile, string $target): array
    {
        // Only explicit paths count, so `vendor/name` never means a directory by that name.
        if (!preg_match('#^\.{0,2}/#', $target)) {
            // Composer takes `name:constraint`, `name=constraint` and `name constraint`.
            $name = strtolower((string) strtok($target, ":= \t"));
            // A path repository left from an earlier install would win over the registry.
            self::prunePathRepo($composerFile, $name);
            return [$target, $name, false];
        }
        $path = realpath($target) ?: $target;
        $name = self::nameAt($path);
        if ($name === '') {
            Runner::error("No package name in '$path/composer.json'.");
        }
        self::prunePathRepo($composerFile, $name);
        $manifest = self::readJson($composerFile);
        $repos = is_array($manifest['repositories'] ?? null) ? $manifest['repositories'] : [];
        $repos[] = ['type' => 'path', 'url' => $path, 'options' => ['symlink' => false]];
        $manifest['repositories'] = $repos;
        $manifest['extra']['mw-cli']['paths'][$name] = $path;
        self::writeJson($composerFile, $manifest);
        return ["$name:@dev", $name, true];
    }

    private static function prunePathRepo(string $composerFile, string $name): void
    {
        $manifest = self::readJson($composerFile);
        $oldPath = is_string($manifest['extra']['mw-cli']['paths'][$name] ?? null)
            ? $manifest['extra']['mw-cli']['paths'][$name]
            : null;
        $repos = is_array($manifest['repositories'] ?? null) ? $manifest['repositories'] : [];
        $manifest['repositories'] = array_values(array_filter(
            $repos,
            static fn (mixed $repo): bool => !is_array($repo)
                || ($repo['type'] ?? null) !== 'path'
                || !is_string($repo['url'] ?? null)
                || ($repo['url'] !== $oldPath && self::nameAt($repo['url']) !== $name)
        ));
        unset($manifest['extra']['mw-cli']['paths'][$name]);
        self::writeJson($composerFile, $manifest);
    }

    /**
     * @param list<string> $args
     */
    private static function runComposer(string $dir, array $args): void
    {
        // Without --no-plugins, Composer stops at any plugin a package depends on, because the
        // packages' composer.json allows none. Packages are installed into vendor/ without them.
        $cmd = array_map(
            'escapeshellarg',
            ['composer', "--working-dir=$dir", '--no-interaction', '--no-plugins', ...$args]
        );
        passthru(implode(' ', $cmd), $code);
        if ($code !== 0) {
            Runner::error("composer exited with code $code.");
        }
    }

    /**
     * @return array<string,mixed>
     */
    private static function readJson(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $raw = file_get_contents($file);
        $data = $raw === false ? null : json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string,mixed> $data
     */
    private static function writeJson(string $file, array $data): void
    {
        // A path that isn't UTF-8 can't be encoded; writing anyway would empty the file.
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            Runner::error("Can't write '$file': " . json_last_error_msg() . '.');
        }
        file_put_contents($file, "$json\n");
    }
}
