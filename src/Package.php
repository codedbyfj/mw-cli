<?php

declare(strict_types=1);

namespace MwCli;

use FilesystemIterator;
use PharData;
use PharException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;
use UnexpectedValueException;

/**
 * Manages the command packages in the packages directory, which is a Composer project of its
 * own: its composer.json requires the installed packages. A package from a directory, a git URL
 * or a .zip file needs a repository there too; extra.mw-cli.sources records which one, so that
 * it goes with the package. Package names are kept in lower case, as Composer compares them.
 */
final class Package
{
    public const FIELDS = [
        'name', 'authors', 'version', 'update', 'update_version', 'description', 'commands',
    ];

    // Composer's own pattern for package names. A name becomes a directory under local/, so it
    // must not hold `..` or any other path.
    private const NAME = '#^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$#';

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
     * The installed packages, without their dependencies, or the one named. The update fields
     * need Composer to ask the repositories, so they stay empty without $checkUpdates.
     *
     * @return list<array<string,string>>
     */
    public static function rows(string $dir, bool $checkUpdates, ?string $only = null): array
    {
        $required = self::required("$dir/composer.json");
        $updates = $checkUpdates && $required ? self::updates($dir) : null;
        $rows = [];
        foreach (self::installed($dir) as $pkg) {
            $name = strtolower($pkg['name']);
            if (!array_key_exists($name, $required) || ($only !== null && $name !== $only)) {
                continue;
            }
            $rows[] = [
                'name' => $pkg['name'],
                'authors' => $pkg['authors'],
                'version' => $pkg['version'],
                'update' => match (true) {
                    $updates === null => '',
                    isset($updates[$name]) => 'available',
                    default => 'none',
                },
                'update_version' => $updates[$name] ?? '',
                'description' => $pkg['description'],
                'commands' => implode(', ', array_keys($pkg['commands'])),
            ];
        }
        return $rows;
    }

    /**
     * @return array<string,string>
     */
    public static function get(string $dir, string $name, bool $checkUpdates): array
    {
        $name = self::installedName($dir, $name);
        return self::rows($dir, $checkUpdates, $name)[0]
            ?? Runner::error("Package '$name' is required, but its files are missing.");
    }

    public static function isInstalled(string $dir, string $name): bool
    {
        return array_key_exists(strtolower($name), self::required("$dir/composer.json"));
    }

    public static function path(string $dir, ?string $name): string
    {
        // Composer installs into the name as the package writes it, which may have upper case.
        return $name === null ? $dir : "$dir/vendor/" . self::get($dir, $name, false)['name'];
    }

    /**
     * Installs a package: vendor/name[:constraint], a git URL, a .zip file or URL, or a local
     * directory.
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
        $required = self::required($composerFile);
        $lock = null;
        $name = null;
        try {
            [$requirement, $name, $local] = self::prepareTarget($dir, $target);
            // Composer keeps an installed package from a directory even when its files changed,
            // so a reinstall from one removes it first, if the lock file allows a rollback.
            $reinstall = $local
                && array_key_exists($name, $required)
                && is_file("$dir/composer.lock");
            $lock = $reinstall ? (string) file_get_contents("$dir/composer.lock") : null;
            $reinstall && self::runComposer($dir, ['remove', '--', $name]);
            self::runComposer($dir, ['require', '--', $requirement]);
        } catch (ExitException $exception) {
            self::rollBack($dir, $manifest, $lock);
            throw $exception;
        } finally {
            self::pruneExtracts($dir, $name);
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
     * Composer undoes a failed require, but not the repository added for it, and not the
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

    public static function uninstall(string $dir, string $name): void
    {
        $name = self::installedName($dir, $name);
        self::runComposer($dir, ['remove', '--', $name]);
        self::pruneSource("$dir/composer.json", $name);
        self::pruneExtracts($dir, $name);
    }

    /**
     * Updates the packages named, or all of them, within their version constraints.
     *
     * @param list<string> $names
     */
    public static function update(string $dir, array $names): void
    {
        if (!self::required("$dir/composer.json")) {
            Runner::error('No packages are installed.');
        }
        $names = array_map(static fn (string $name): string => self::installedName($dir, $name), $names);
        self::runComposer($dir, ['update', '--', ...$names]);
    }

    private static function installedName(string $dir, string $name): string
    {
        $name = strtolower($name);
        if (!array_key_exists($name, self::required("$dir/composer.json"))) {
            Runner::error("Package '$name' is not installed.");
        }
        return $name;
    }

    /**
     * The package name in a directory's composer.json, in lower case.
     */
    private static function nameAt(string $dir): string
    {
        $name = self::readJson("$dir/composer.json")['name'] ?? '';
        $name = is_string($name) ? strtolower($name) : '';
        return preg_match(self::NAME, $name) ? $name : '';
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
     * @return list<array{name: string, version: string, authors: string, description: string,
     *     commands: array<string,string>}>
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
            $authors = is_array($pkg['authors'] ?? null) ? $pkg['authors'] : [];
            $out[] = [
                'name' => $pkg['name'],
                'version' => self::text($pkg['version'] ?? null),
                'authors' => implode(', ', array_filter(array_map(
                    static fn (mixed $author): string => is_array($author)
                        ? self::text($author['name'] ?? null)
                        : '',
                    $authors
                ))),
                'description' => self::text($pkg['description'] ?? null),
                'commands' => array_filter(
                    $extra,
                    static fn (mixed $class, mixed $cmd): bool => is_string($cmd) && is_string($class),
                    ARRAY_FILTER_USE_BOTH
                ),
            ];
        }
        return $out;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * The newest version of each package with an update, from `composer outdated`, which lists
     * only those. A failed check leaves the update fields empty.
     *
     * @return array<string,string>|null Latest versions by lower-case name, or null on failure.
     */
    private static function updates(string $dir): ?array
    {
        // With a package name, Composer prints another JSON shape, so this asks for all of them.
        // --minor-only leaves out new major versions, which `update` doesn't install under the
        // usual ^ constraint. A tighter constraint, such as ~1.2.0, can still show an update.
        $args = ['outdated', '--direct', '--minor-only', '--format=json'];
        $data = json_decode(self::composerOutput($dir, $args) ?? '', true);
        if (!is_array($data) || !is_array($data['installed'] ?? null)) {
            Runner::warning("Couldn't check for updates.");
            return null;
        }
        $out = [];
        foreach ($data['installed'] as $pkg) {
            if (is_string($pkg['name'] ?? null) && is_string($pkg['latest'] ?? null)) {
                $out[strtolower($pkg['name'])] = $pkg['latest'];
            }
        }
        return $out;
    }

    /**
     * The requirement for Composer, the package name, and whether Composer installs the package
     * from a local directory, where it doesn't notice changed files.
     *
     * @return array{0: string, 1: string, 2: bool}
     */
    private static function prepareTarget(string $dir, string $target): array
    {
        $composerFile = "$dir/composer.json";
        if (preg_match('/\.zip$/i', $target)) {
            $path = self::unzip($dir, $target);
            $name = self::nameAt($path);
            return [self::addSource($composerFile, $name, 'path', $path), $name, true];
        }
        // A URL that isn't a .zip file is a git repository.
        if (preg_match('#^(git@|[a-z][a-z0-9+.-]*://)#i', $target)) {
            $name = self::gitName($dir, $target);
            return [self::addSource($composerFile, $name, 'git', $target), $name, false];
        }
        // Only explicit paths count, so `vendor/name` never means a directory by that name.
        if (preg_match('#^\.{0,2}/#', $target)) {
            $path = realpath($target) ?: $target;
            $name = self::nameAt($path);
            if ($name === '') {
                Runner::error("No valid package name in '$path/composer.json'.");
            }
            return [self::addSource($composerFile, $name, 'path', $path), $name, true];
        }
        // Composer takes `name:constraint`, `name=constraint` and `name constraint`.
        $name = strtolower((string) strtok($target, ":= \t"));
        // A package installed from a git URL, a .zip file or a directory comes from there again,
        // never from a namesake in a registry. Uninstalling it first frees the name.
        $source = self::readJson($composerFile)['extra']['mw-cli']['sources'][$name] ?? null;
        if (is_string($source)) {
            strtolower($target) === $name || Runner::error(
                "Package '$name' comes from '$source'. Uninstall it to install another version."
            );
            return self::prepareTarget($dir, $source);
        }
        // A path repository from an earlier install would win over the registry.
        self::pruneSource($composerFile, $name);
        $url = self::gitFallback($dir, $name);
        if ($url === null) {
            return [$target, $name, false];
        }
        Runner::warning(
            "Package '$name' isn't in any Composer repository. Installing it from '$url'."
        );
        $requirement = self::addSource($composerFile, $name, 'git', $url);
        return [strtolower($target) === $name ? $requirement : $target, $name, false];
    }

    /**
     * Adds the repository a package comes from and returns the requirement for its newest
     * version, including development versions: a directory has no other, and a git repository
     * gets its default branch. The type git makes Composer clone a repository on any host, where
     * vcs would ask GitHub's or GitLab's API, or turn a GitLab URL into an SSH one.
     */
    private static function addSource(string $composerFile, string $name, string $type, string $url): string
    {
        self::pruneSource($composerFile, $name);
        $manifest = self::readJson($composerFile);
        $repos = is_array($manifest['repositories'] ?? null) ? $manifest['repositories'] : [];
        $repos[] = ['type' => $type, 'url' => $url]
            + ($type === 'path' ? ['options' => ['symlink' => false]] : []);
        $manifest['repositories'] = $repos;
        $manifest['extra']['mw-cli']['sources'][$name] = $url;
        self::writeJson($composerFile, $manifest);
        return "$name:@dev";
    }

    /**
     * Removes the repository recorded for the package, and any path repository whose directory
     * holds it.
     */
    private static function pruneSource(string $composerFile, string $name): void
    {
        $manifest = self::readJson($composerFile);
        $source = $manifest['extra']['mw-cli']['sources'][$name] ?? null;
        $repos = is_array($manifest['repositories'] ?? null) ? $manifest['repositories'] : [];
        $kept = array_filter(
            $repos,
            static fn (mixed $repo): bool => !is_array($repo)
                || !is_string($repo['url'] ?? null)
                || ($repo['url'] !== $source
                    && (($repo['type'] ?? null) !== 'path' || self::nameAt($repo['url']) !== $name))
        );
        // The object form keeps its keys, which can mean something, as "packagist.org": false does.
        $manifest['repositories'] = array_is_list($repos) ? array_values($kept) : $kept;
        unset($manifest['extra']['mw-cli']['sources'][$name]);
        self::writeJson($composerFile, $manifest);
    }

    /**
     * A git URL for a package that none of Composer's repositories has, Packagist or one the user
     * configured: the repository vendor/name on GitHub, or else on GitLab. Null if neither has it.
     * Only Composer's "not found" counts, so a failed request never picks a namesake on GitHub.
     */
    private static function gitFallback(string $dir, string $name): ?string
    {
        if (!preg_match('#^[a-z0-9_.-]+/[a-z0-9_.-]+$#', $name)) {
            return null;
        }
        exec(self::composerCommand($dir, ['show', '--all', '--', $name]) . ' 2>&1', $output, $code);
        if ($code === 0 || !str_contains(implode("\n", $output), "\"$name\" not found")) {
            return null;
        }
        foreach (['https://github.com', 'https://gitlab.com'] as $host) {
            $url = "$host/$name.git";
            if (self::git(['ls-remote', '--exit-code', '--quiet', $url, 'HEAD']) !== null) {
                return $url;
            }
        }
        return null;
    }

    /**
     * The package name in a git repository, from a shallow clone.
     */
    private static function gitName(string $dir, string $url): string
    {
        $tmp = "$dir/local/.clone-" . bin2hex(random_bytes(4));
        $error = self::git(['clone', '--quiet', '--depth', '1', '--', $url, $tmp]) === null;
        $name = self::nameAt($tmp);
        self::removeDir($tmp);
        if ($error) {
            Runner::error("Can't clone '$url'.");
        }
        return $name !== '' ? $name : Runner::error("No valid package name in '$url'.");
    }

    /**
     * Extracts a .zip file, downloaded first if it is a URL, into local/<vendor>/<name> in the
     * packages directory. Its composer.json may be at the top, or in the only folder at the top
     * as in an archive of a repository.
     */
    private static function unzip(string $dir, string $zip): string
    {
        // Composer refuses plain http too: anyone on the way could swap the code. file:// is local.
        if (preg_match('#^(?!https://|file://)[a-z][a-z0-9+.-]*://#i', $zip)) {
            Runner::error("'$zip' isn't a secure URL. Use https:// instead.");
        }
        $tmp = "$dir/local/.zip-" . bin2hex(random_bytes(4));
        @mkdir($tmp, 0755, true);
        try {
            $file = $zip;
            if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $zip)) {
                $file = "$tmp.zip";
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
                @copy($zip, $file) || Runner::error("Can't download '$zip'.");
            }
            (new PharData($file))->extractTo($tmp);
            $json = (glob("$tmp/composer.json") ?: glob("$tmp/*/composer.json") ?: [])[0] ?? null;
            $root = $json === null ? $tmp : dirname($json);
            $name = self::nameAt($root);
            if ($name === '') {
                Runner::error("No valid package name in '$zip'.");
            }
            // A directory of its own, so a failed reinstall leaves the earlier files in place.
            $path = "$dir/local/$name@" . bin2hex(random_bytes(4));
            @mkdir(dirname($path), 0755, true);
            rename($root, $path) || Runner::error("Can't move the package to '$path'.");
            return $path;
        } catch (UnexpectedValueException | PharException $exception) {
            Runner::error("Can't extract '$zip': " . rtrim($exception->getMessage(), '.') . '.');
        } finally {
            self::removeDir($tmp);
            @unlink("$tmp.zip");
        }
    }

    /**
     * Removes the files extracted from .zip files for the package, except those its recorded
     * source points to: after an install the new ones, after a rollback or before it the old ones.
     */
    private static function pruneExtracts(string $dir, ?string $name): void
    {
        // A name typed for the registry isn't checked and might be `..` or a glob pattern.
        if ($name === null || !preg_match(self::NAME, $name)) {
            return;
        }
        $source = self::readJson("$dir/composer.json")['extra']['mw-cli']['sources'][$name] ?? null;
        // A directory install records its real path, which may differ through a link.
        $keep = is_string($source) ? realpath($source) : false;
        foreach (glob("$dir/local/$name@*", GLOB_ONLYDIR) ?: [] as $path) {
            realpath($path) === $keep || self::removeDir($path);
        }
    }

    /**
     * Removes the directory with everything in it. Links, the path itself included, are removed,
     * not followed.
     */
    public static function removeDir(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- nothing there is fine.
            @unlink($path);
            return;
        }
        // A subdirectory it can't read is skipped, and stays with the directories above it.
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        foreach ($items as $item) {
            /** @var SplFileInfo $item */
            $remove = $item->isDir() && !$item->isLink() ? 'rmdir' : 'unlink';
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the caller checks what's left.
            @$remove($item->getPathname());
        }
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the caller checks what's left.
        @rmdir($path);
    }

    /**
     * Runs git without prompts, for a password for example. Returns its output, or null if it
     * failed.
     *
     * @param list<string> $args
     */
    private static function git(array $args): ?string
    {
        $cmd = implode(' ', array_map('escapeshellarg', ['git', ...$args]));
        exec("GIT_TERMINAL_PROMPT=0 $cmd 2>&1", $output, $code);
        return $code === 0 ? implode("\n", $output) : null;
    }

    /**
     * @param list<string> $args
     */
    private static function runComposer(string $dir, array $args): void
    {
        passthru(self::composerCommand($dir, $args), $code);
        if ($code !== 0) {
            Runner::error("composer exited with code $code.");
        }
    }

    /**
     * Composer's output, without its messages on stderr, or null if it failed.
     *
     * @param list<string> $args
     */
    private static function composerOutput(string $dir, array $args): ?string
    {
        exec(self::composerCommand($dir, $args) . ' 2>/dev/null', $output, $code);
        return $code === 0 ? implode("\n", $output) : null;
    }

    /**
     * @param list<string> $args
     */
    private static function composerCommand(string $dir, array $args): string
    {
        // Without --no-plugins, Composer stops at any plugin a package depends on, because the
        // packages' composer.json allows none. Packages are installed into vendor/ without them.
        return implode(' ', array_map(
            'escapeshellarg',
            ['composer', "--working-dir=$dir", '--no-interaction', '--no-plugins', ...$args]
        ));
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
