<?php

declare(strict_types=1);

namespace MwCli;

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
        if (is_file($autoload)) {
            require_once $autoload;
        }
        $commands = [];
        foreach (self::installed($dir) as $pkg) {
            foreach ($pkg['commands'] as $name => $class) {
                if (is_subclass_of($class, Command::class)) {
                    $commands[$name] = $class;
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
            if (!array_key_exists($pkg['name'], $required)) {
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
        [$requirement, $pathName] = self::prepareTarget($composerFile, $target);
        try {
            if ($pathName !== null && array_key_exists($pathName, self::required($composerFile))) {
                self::runComposer($dir, ['remove', '--no-interaction', $pathName]);
            }
            self::runComposer($dir, ['require', '--no-interaction', $requirement]);
        } catch (ExitException $exception) {
            if ($pathName !== null) {
                self::prunePathRepo($composerFile, $pathName);
            }
            throw $exception;
        }
        [$packageName] = explode(':', $requirement, 2);
        $commands = [];
        foreach (self::installed($dir) as $pkg) {
            if ($pkg['name'] === $packageName) {
                $commands = array_keys($pkg['commands']);
                break;
            }
        }
        return ['name' => $packageName, 'commands' => $commands];
    }

    /**
     * Uninstalls an installed package by name.
     */
    public static function uninstall(string $dir, string $name): void
    {
        $composerFile = "$dir/composer.json";
        if (!array_key_exists($name, self::required($composerFile))) {
            Runner::error("Package '$name' is not installed.");
        }
        self::runComposer($dir, ['remove', '--no-interaction', $name]);
        self::prunePathRepo($composerFile, $name);
    }

    /**
     * @return array<string,mixed>
     */
    private static function required(string $composerFile): array
    {
        $manifest = self::readJson($composerFile);
        return is_array($manifest['require'] ?? null) ? $manifest['require'] : [];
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
     * @return array{0: string, 1: ?string}
     */
    private static function prepareTarget(string $composerFile, string $target): array
    {
        $isPath = str_starts_with($target, '/')
            || str_starts_with($target, './')
            || str_starts_with($target, '../');
        if (!$isPath) {
            return [$target, null];
        }
        $path = realpath($target) ?: $target;
        $pkgJson = self::readJson("$path/composer.json");
        $name = $pkgJson['name'] ?? null;
        if (!is_string($name) || $name === '') {
            Runner::error("No package name in '$path/composer.json'.");
        }
        self::prunePathRepo($composerFile, $name);
        $manifest = self::readJson($composerFile);
        $repos = is_array($manifest['repositories'] ?? null) ? $manifest['repositories'] : [];
        $repos[] = ['type' => 'path', 'url' => $path, 'options' => ['symlink' => false]];
        $manifest['repositories'] = $repos;
        $manifest['extra']['mw-cli']['paths'][$name] = $path;
        self::writeJson($composerFile, $manifest);
        return ["$name:@dev", $name];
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
                || ($repo['url'] !== $oldPath
                    && (self::readJson($repo['url'] . '/composer.json')['name'] ?? null) !== $name)
        ));
        if (isset($manifest['extra']['mw-cli']['paths'][$name])) {
            unset($manifest['extra']['mw-cli']['paths'][$name]);
        }
        self::writeJson($composerFile, $manifest);
    }

    /**
     * @param list<string> $args
     */
    private static function runComposer(string $dir, array $args): void
    {
        $cmd = array_map('escapeshellarg', ['composer', '--working-dir=' . $dir, ...$args]);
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
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        file_put_contents($file, $json);
    }
}
