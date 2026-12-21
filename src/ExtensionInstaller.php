<?php

declare(strict_types=1);

namespace MwCli;

use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Registration\VersionChecker;
use MediaWiki\Shell\Shell;
use MwCli\Command\Config;
use UnexpectedValueException;

/**
 * Installs extensions or skins, for `mw extension install` and `mw skin install`: by name from
 * the tarballs that mediawiki.org's ExtensionDistributor offers for each branch, or from an
 * archive, a git repository or a directory.
 */
final class ExtensionInstaller
{
    // The API module is marked internal, but it is what Special:ExtensionDistributor uses.
    private const API = 'https://www.mediawiki.org/w/api.php';
    // PharData tells the format by the extension.
    private const ARCHIVE = '/\.(zip|tar\.gz|tar)([?#].*)?$/i';
    private const URL = '#^(git@|[a-z][a-z0-9+.-]*://)#i';
    // Only explicit paths count, so a name never means a directory by that name.
    private const PATH = '#^\.{0,2}/#';

    /**
     * @param bool $skins Skins (skin.json, wfLoadSkin) rather than extensions.
     * @param string $directory Where they are installed.
     */
    private function __construct(
        private readonly Download $download,
        private readonly ExtensionRegistry $registry,
        private readonly bool $skins,
        private readonly string $directory
    ) {
    }

    public static function extensions(
        Download $download,
        ExtensionRegistry $registry,
        string $directory
    ): self {

        return new self($download, $registry, false, $directory);
    }

    public static function skins(
        Download $download,
        ExtensionRegistry $registry,
        string $directory
    ): self {

        return new self($download, $registry, true, $directory);
    }

    /**
     * Installs the sources, and with $activate loads them in $settings. A name is downloaded
     * from the branch, by default the one of the installed MediaWiki; a git repository is cloned
     * from the branch, by default its own default one. With $withDependencies, those they
     * require that aren't active come along. Everything is fetched and checked before the first
     * one is moved into the directory.
     *
     * @param string[] $sources Names, archives (files or URLs), git URLs and directories.
     */
    public function install(
        array $sources,
        ?string $branch,
        bool $force,
        bool $activate,
        bool $withDependencies,
        string $settings
    ): void {

        $sources = array_values(array_unique($sources));
        $names = array_values(array_filter($sources, self::isName(...)));
        $this->checkTargets($names, $force);
        $activate && !is_writable($settings) && Runner::error("Can't write '$settings'.");
        $release = $branch ?? self::defaultBranch();

        $random = bin2hex(random_bytes(4));
        $staging = "$this->directory/.mw-install-$random";
        @mkdir($staging, 0755) || Runner::error("Can't create '$staging'.");
        $moves = [];
        try {
            $manifests = $this->stageNames($names, $release, $staging);
            foreach (array_diff($sources, $names) as $source) {
                Runner::progress("Installing {$this->kind()} from '$source'.");
                [$name, $manifest] = $this->stage($source, null, $branch, $staging);
                $manifests[$name] = $manifest;
            }
            // Dependencies come from the branch of the names, or else that of MediaWiki.
            $depsBranch = $names === [] ? self::defaultBranch() : $release;
            $existing = $withDependencies
                ? $this->stageDependencies($manifests, $depsBranch, $staging)
                : [];
            $this->checkTargets(array_keys($manifests), $force);
            $all = $manifests + $existing;
            // Active ones run the new code with the next request, like those --activate loads.
            $isLive = fn (array $manifest, string $name): bool
                => $activate || $this->isLoaded($name, $manifest);
            $live = array_filter($all, $isLive, ARRAY_FILTER_USE_BOTH);
            // Without --activate, what active ones newly require stays unloaded.
            $unloaded = $withDependencies && !$activate ? $this->missing($live) : [];
            $unloaded === [] || Runner::error(
                "Active {$this->kind()}s require " . implode(', ', $unloaded) . '. Use --activate.'
            );
            $this->checkLive($live, array_keys($manifests), "$staging/new");
            $update = $activate ? $this->settingsUpdate($all, $settings) : null;
            $names = array_keys($manifests);
            $moves = $this->putInPlace($names, "$staging/new", $random, $settings, $update);
        } finally {
            Package::removeDir($staging);
        }
        $activate && $this->activate($all);
        $count = count($manifests);
        Runner::success("Installed $count of $count {$this->kind()}s.");
        $this->warnAboutRest($manifests, $live);
        foreach ($moves as [, $old]) {
            Package::removeDir($old);
            is_dir($old) && Runner::warning("Can't remove all of '$old'.");
        }
    }

    /**
     * Warns about what is left to do: the database changes of those that will be loaded, and the
     * Composer dependencies that one loads but doesn't have, as in a git repository.
     *
     * @param array<string,array<string,mixed>> $manifests Those installed, by name.
     * @param array<string,array<string,mixed>> $live Those that will be loaded, by name.
     */
    private function warnAboutRest(array $manifests, array $live): void
    {
        $kind = ucfirst($this->kind());
        foreach ($live as $name => $manifest) {
            // Extensions add their tables through this hook, which update.php runs.
            isset($manifest['Hooks']['LoadExtensionSchemaUpdates']) && Runner::warning(
                "$kind '$name' may need database changes: run 'mw core update-db'."
            );
        }
        foreach (array_diff_key($manifests, $live) as $name => $manifest) {
            $dir = "$this->directory/$name";
            self::lacksVendor($manifest, $dir) && Runner::warning(
                "$kind '$name' needs its Composer dependencies: run 'composer install' in '$dir'."
            );
        }
    }

    /**
     * Fails unless those that will be loaded can be: their dependencies, and the Composer
     * dependencies they load.
     *
     * @param array<string,array<string,mixed>> $live By name.
     * @param list<string> $staged Those in $new; the others are in the directory already.
     */
    private function checkLive(array $live, array $staged, string $new): void
    {
        $this->checkDependencies($live);
        foreach ($live as $name => $manifest) {
            $dir = in_array($name, $staged, true) ? "$new/$name" : "$this->directory/$name";
            self::lacksVendor($manifest, $dir) && Runner::error(
                ucfirst($this->kind()) . " '$name' lacks the Composer dependencies it loads. "
                . "Install it without --activate, then run 'composer install' in its directory."
            );
        }
    }

    /**
     * Whether it loads Composer's autoloader but has none, as in a git repository. MediaWiki
     * skips a missing vendor/autoload.php, and fails once a class from there is used.
     *
     * @param array<string,mixed> $manifest
     */
    private static function lacksVendor(array $manifest, string $dir): bool
    {
        $loads = ($manifest['load_composer_autoloader'] ?? false) === true;
        return $loads && !is_file("$dir/vendor/autoload.php");
    }

    /**
     * Writes the settings, then moves the directories in $new into place. Returns the moves.
     *
     * @param list<string> $names
     * @param array{0:string,1:string}|null $settingsUpdate From settingsUpdate().
     * @return array<string,array{0:string,1:string}> As swap() takes them.
     */
    private function putInPlace(
        array $names,
        string $new,
        string $random,
        string $settings,
        ?array $settingsUpdate
    ): array {

        // The old directories go outside the staging directory, so that one that can't be
        // moved back isn't removed with it.
        $moves = [];
        foreach ($names as $name) {
            $old = "$this->directory/.mw-old-$name-$random";
            $moves["$this->directory/$name"] = ["$new/$name", $old];
        }
        // The settings first, so that a failed write leaves the directories as they were.
        $settingsUpdate === null || Config::write($settings, ...$settingsUpdate);
        $restore = $settingsUpdate === null ? [] : array_reverse($settingsUpdate);
        $undo = static fn () => $restore === [] || Config::write($settings, ...$restore);
        self::swap($moves, $undo);
        return $moves;
    }

    /**
     * Moves each new directory to its target, keyed by target. Whatever is at a target goes to
     * its old path first. If a move fails, the ones before it are undone, then $undo runs, and
     * it fails.
     *
     * @param array<string,array{0:string,1:string}> $moves Target => [new, old].
     */
    public static function swap(array $moves, callable $undo): void
    {
        $done = [];
        foreach ($moves as $to => [$from, $old]) {
            $replace = file_exists($to) || is_link($to);
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
            $aside = !$replace || @rename($to, $old);
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
            $moved = $aside && @rename($from, $to);
            $done[] = [$to, $from, $aside && $replace ? $old : null, $moved];
            if ($moved) {
                continue;
            }
            foreach (array_reverse($done) as [$doneTo, $doneFrom, $doneOld, $doneMoved]) {
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort.
                $doneMoved && @rename($doneTo, $doneFrom);
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort.
                $doneOld === null || @rename($doneOld, $doneTo);
            }
            $undo();
            Runner::error("Can't move '$from' to '$to'.");
        }
    }

    /**
     * Fails if a name isn't valid, or its directory exists and isn't to be replaced.
     *
     * @param list<string> $names
     */
    private function checkTargets(array $names, bool $force): void
    {
        foreach ($names as $name) {
            // The name becomes a directory, so it must not be `..` or hold a path.
            $valid = preg_match('/^[A-Za-z0-9][\w.-]*$/D', $name) === 1;
            $valid || Runner::error("Invalid {$this->kind()} name '$name'.");
            $target = "$this->directory/$name";
            // A link to nowhere counts too: it would be moved aside and removed.
            $exists = (file_exists($target) || is_link($target)) && !$force;
            $exists && Runner::error("'$target' already exists. Use --force to replace it.");
        }
    }

    /**
     * The branch of the installed MediaWiki, e.g. REL1_43. A master build, such as
     * 1.48.0-alpha, has no release branch yet; a release candidate has one.
     */
    private static function defaultBranch(): string
    {
        $version = explode('.', MW_VERSION);
        $master = preg_match('/-(alpha|wmf)/', MW_VERSION) === 1;
        return $master ? 'master' : "REL{$version[0]}_{$version[1]}";
    }

    /**
     * Fails unless the extensions and skins each of $live needs are active, or in $live, in the
     * versions it needs, and the abilities it needs, such as running shell commands, are there.
     * The other active extensions and skins must accept their new versions. MediaWiki fails on
     * every request otherwise, mw included. $live are the ones that will be loaded: those to
     * activate, and those active already.
     *
     * @param array<string,array<string,mixed>> $live By name.
     */
    private function checkDependencies(array $live): void
    {
        $credits = $this->registry->getAllThings();
        $replaced = [];
        foreach ($live as $name => $manifest) {
            $registered = self::registeredName($name, $manifest);
            $version = $manifest['version'] ?? null;
            $credits[$registered] = ['name' => $registered, 'version' => $version];
            $replaced[$registered] = true;
        }
        foreach ($live as $name => $manifest) {
            $requires = (array) ($manifest['requires'] ?? []);
            $keys = ['extensions' => 1, 'skins' => 1, 'platform' => 1];
            self::checkRequirements($name, array_intersect_key($requires, $keys), $credits);
        }
        // The other active ones must accept the new versions too, if they need one of them.
        foreach (array_diff_key($this->registry->getAllThings(), $replaced) as $other => $info) {
            $json = json_decode((string) @file_get_contents((string) ($info['path'] ?? '')), true);
            $requires = is_array($json['requires'] ?? null) ? $json['requires'] : [];
            $needs = array_intersect_key($requires, ['extensions' => 1, 'skins' => 1]);
            self::checkRequirements((string) $other, $needs, $credits);
        }
    }

    /**
     * The contents of $settings before and after the lines that load the ones not loaded yet,
     * or null if all are.
     *
     * @param array<string,array<string,mixed>> $manifests By name.
     * @return array{0:string,1:string}|null
     */
    private function settingsUpdate(array $manifests, string $settings): ?array
    {
        $load = $this->skins ? 'wfLoadSkin' : 'wfLoadExtension';
        $statements = [];
        foreach ($manifests as $name => $manifest) {
            $this->isLoaded($name, $manifest) || $statements[] = "$load( '$name' );";
        }
        return $statements === [] ? null : Config::withStatements($settings, $statements);
    }

    /**
     * Says which were activated, and which were active already.
     *
     * @param array<string,array<string,mixed>> $manifests By name.
     */
    private function activate(array $manifests): void
    {
        $kind = $this->kind();
        foreach ($manifests as $name => $manifest) {
            $loaded = $this->isLoaded($name, $manifest);
            $loaded && Runner::warning(ucfirst($kind) . " '$name' is already active.");
            $loaded || Runner::success("Activated $kind '$name'.");
        }
    }

    /**
     * Whether it was loaded when mw started. The registry knows it by the name in its
     * manifest, which can differ from its directory: SyntaxHighlight_GeSHi is SyntaxHighlight.
     *
     * @param array<string,mixed> $manifest
     */
    private function isLoaded(string $name, array $manifest): bool
    {
        // A new version can have another name: then the one loaded from its directory counts.
        $file = "$this->directory/$name/" . ($this->skins ? 'skin.json' : 'extension.json');
        $paths = array_column($this->registry->getAllThings(), 'path');
        return $this->registry->isLoaded(self::registeredName($name, $manifest))
            || in_array($file, $paths, true);
    }

    /**
     * @param array<string,mixed> $manifest
     */
    private static function registeredName(string $name, array $manifest): string
    {
        $registered = $manifest['name'] ?? null;
        return is_string($registered) && $registered !== '' ? $registered : $name;
    }

    private function kind(): string
    {
        return $this->skins ? 'skin' : 'extension';
    }

    /**
     * The download URL of each name on the branch.
     *
     * @param list<string> $names
     * @return array<string,string>
     */
    private function downloads(array $names, string $branch, string $staging): array
    {
        $kind = $this->kind();
        $found = [];
        // The API takes 50 names at a time and drops the rest.
        foreach (array_chunk($names, 50) as $chunk) {
            $query = http_build_query([
                'action' => 'query',
                'list' => 'extdistbranches',
                ($this->skins ? 'edbskins' : 'edbexts') => implode('|', $chunk),
                'format' => 'json',
                'formatversion' => 2,
            ]);
            $file = "$staging/api.json";
            $this->fetch(self::API . "?$query", $file, 25);
            $json = json_decode((string) file_get_contents($file), true);
            is_array($json) || Runner::error("Can't look up the downloads at mediawiki.org.");
            $found += (array) ($json['query']['extdistbranches'][$kind . 's'] ?? []);
        }
        $urls = [];
        foreach ($names as $name) {
            // Unknown names come back only as a warning.
            $branches = $found[$name] ?? null;
            is_array($branches) || Runner::error("Unknown $kind '$name'.");
            unset($branches['source']);
            $url = $branches[$branch] ?? null;
            if (!is_string($url)) {
                $available = implode(', ', array_keys($branches));
                Runner::error(
                    ucfirst($kind) . " '$name' has no download for $branch. "
                    . "Use --branch with one of: $available."
                );
            }
            // Anyone on the way could swap the code of a plain http download.
            str_starts_with($url, 'https://') || Runner::error("'$url' isn't a secure URL.");
            $urls[$name] = $url;
        }
        return $urls;
    }

    /**
     * Stages the named ones from mediawiki.org and returns their manifests by name.
     *
     * @param list<string> $names
     * @return array<string,array<string,mixed>>
     */
    private function stageNames(array $names, string $branch, string $staging): array
    {
        $manifests = [];
        foreach ($names === [] ? [] : $this->downloads($names, $branch, $staging) as $name => $url) {
            Runner::progress("Installing {$this->kind()} '$name' ($branch).");
            $manifests[$name] = $this->stage($url, $name, null, $staging)[1];
        }
        return $manifests;
    }

    /**
     * Stages from mediawiki.org what those in $manifests require and isn't active, and what that
     * requires, and adds it to $manifests. Returns the manifests of those among them that are
     * installed already, which are activated but not replaced.
     *
     * @param array<string,array<string,mixed>> $manifests By name.
     * @return array<string,array<string,mixed>>
     */
    private function stageDependencies(array &$manifests, string $branch, string $staging): array
    {
        $existing = [];
        $handled = [];
        $missing = $this->missing($manifests);
        while ($missing !== []) {
            $new = [];
            foreach ($missing as $need) {
                $name = $this->directoryFor($need);
                $this->checkTargets([$name], true);
                $dir = "$this->directory/$name";
                // Still missing once handled: the directory or download by that name is another.
                $other = isset($handled[$need]);
                $other && Runner::error("'$dir' doesn't hold the {$this->kind()} '$need'.");
                $handled[$need] = true;
                if (file_exists($dir)) {
                    $existing[$name] = $this->manifest($dir, $dir);
                    self::checkCore($name, $existing[$name]);
                    continue;
                }
                $new[] = $name;
            }
            $manifests += $this->stageNames($new, $branch, $staging);
            $missing = $this->missing($manifests + $existing);
        }
        return $existing;
    }

    /**
     * The extensions, or skins, those in $have require that are neither among them nor active.
     *
     * @param array<string,array<string,mixed>> $have By name.
     * @return list<string>
     */
    private function missing(array $have): array
    {
        $known = [];
        foreach ($have as $name => $manifest) {
            $known[$name] = $known[self::registeredName($name, $manifest)] = true;
        }
        $missing = [];
        foreach ($have as $manifest) {
            $requires = is_array($manifest['requires'] ?? null) ? $manifest['requires'] : [];
            $needs = (array) ($requires[$this->skins ? 'skins' : 'extensions'] ?? []);
            foreach (array_keys($needs) as $need) {
                $need = (string) $need;
                isset($known[$need]) || $this->registry->isLoaded($need) || $missing[] = $need;
            }
        }
        return array_values(array_unique($missing));
    }

    /**
     * The directory for the extension or skin of this registered name: the one it is loaded
     * from if it is active, which can be named otherwise (SyntaxHighlight is in
     * SyntaxHighlight_GeSHi), or else the name without spaces, as mediawiki.org names it (Page
     * Forms is PageForms). An inactive one under another name doesn't count: it could be a copy
     * such as Foo.old.
     */
    private function directoryFor(string $registered): string
    {
        $loaded = $this->registry->getAllThings()[$registered]['path'] ?? null;
        return is_string($loaded)
            ? basename(dirname($loaded))
            : str_replace(' ', '', $registered);
    }

    /**
     * Whether the source is a name on mediawiki.org rather than an archive, URL or path.
     */
    private static function isName(string $source): bool
    {
        return preg_match(self::ARCHIVE, $source) !== 1
            && preg_match(self::URL, $source) !== 1
            && preg_match(self::PATH, $source) !== 1;
    }

    /**
     * Puts the extension or skin from $source, an archive, a git URL or a directory, into
     * $staging/new/<name>, checks it, and returns its name and manifest. A download from
     * mediawiki.org has $name; any other is named as in its manifest, because MediaWiki loads it
     * from the directory of that name.
     *
     * @return array{0:string,1:array<string,mixed>}
     */
    private function stage(string $source, ?string $name, ?string $branch, string $staging): array
    {
        $work = "$staging/src-" . bin2hex(random_bytes(4));
        $this->fetchTo($work, $source, $name !== null, $branch);
        $file = $this->skins ? 'skin.json' : 'extension.json';
        $root = Archive::root($work, $file) ?? $work;
        $manifest = $this->manifest($root, $source);
        $own = $manifest['name'] ?? null;
        is_string($own) || Runner::error("'$source' has no valid $file.");
        $name ??= $this->directoryFor($own);
        $this->checkTargets([$name], true);

        self::checkCore($name, $manifest);
        $target = "$staging/new/$name";
        is_dir($target) && Runner::error(ucfirst($this->kind()) . " '$name' is given twice.");
        @mkdir("$staging/new", 0755);
        rename($root, $target) || Runner::error("Can't move '$name' in '$staging'.");
        return [$name, $manifest];
    }

    /**
     * Fails unless the MediaWiki and PHP versions it requires are there. The extensions and skins
     * it needs, and abilities such as ability-shell, matter once it is loaded;
     * checkDependencies() checks them then.
     *
     * @param array<string,mixed> $manifest
     */
    private static function checkCore(string $name, array $manifest): void
    {
        $requires = is_array($manifest['requires'] ?? null) ? $manifest['requires'] : [];
        $platform = array_filter(
            (array) ($requires['platform'] ?? []),
            static fn (string $key): bool => $key === 'php' || str_starts_with($key, 'ext-'),
            ARRAY_FILTER_USE_KEY
        );
        $core = array_intersect_key($requires, ['MediaWiki' => true]);
        $platform === [] || $core['platform'] = $platform;
        self::checkRequirements($name, $core);
    }

    /**
     * Extracts, clones or copies $source into $work.
     */
    private function fetchTo(string $work, string $source, bool $download, ?string $branch): void
    {
        if ($download || preg_match(self::ARCHIVE, $source) === 1) {
            $this->extract($source, $work);
            return;
        }
        if (preg_match(self::URL, $source) === 1) {
            // Plain http and git:// are unauthenticated: anyone on the way could swap the code.
            $secure = preg_match('#^((https|ssh|file)://|git@)#i', $source) === 1;
            $secure || Runner::error("'$source' isn't a secure URL.");
            $branchArgs = $branch === null ? [] : ['--branch', $branch];
            $args = ['clone', '--quiet', '--depth', '1', ...$branchArgs, '--', $source, $work];
            Package::git($args) === null && Runner::error("Can't clone '$source'.");
            return;
        }
        is_dir($source) || Runner::error("'$source' isn't a directory.");
        // cp keeps links inside as links, where PHP's copy() follows them; -H follows $source.
        exec('cp -RH ' . escapeshellarg($source) . ' ' . escapeshellarg($work), $output, $code);
        $code === 0 || Runner::error("Can't copy '$source'.");
    }

    /**
     * Extracts the archive, a file or a URL, into $work.
     */
    private function extract(string $source, string $work): void
    {
        $file = $source;
        if (preg_match(self::URL, $source) === 1) {
            // Anyone on the way could swap the code of a plain http download.
            str_starts_with($source, 'https://') || Runner::error("'$source' isn't a secure URL.");
            preg_match(self::ARCHIVE, $source, $match);
            $file = "$work." . ($match[1] ?? 'tar.gz');
            // A large archive over a slow line takes longer than the default timeout.
            $this->fetch($source, $file, 300);
        }
        is_file($file) || Runner::error("Can't read '$source'.");
        Archive::extract($file, $work, $source);
    }

    /**
     * The manifest in $dir, extension.json or skin.json. $source names it in the error.
     *
     * @return array<string,mixed>
     */
    private function manifest(string $dir, string $source): array
    {
        $file = $this->skins ? 'skin.json' : 'extension.json';
        $json = json_decode((string) @file_get_contents("$dir/$file"), true);
        return is_array($json) ? $json : Runner::error("'$source' has no valid $file.");
    }

    /**
     * Fails with the first of the requirements of $name that isn't met.
     *
     * @param array<mixed> $requires As in extension.json.
     * @param array<string,array<string,mixed>> $credits The extensions and skins there are.
     */
    private static function checkRequirements(string $name, array $requires, array $credits = []): void
    {
        // The version without a suffix such as -1ubuntu2, as MediaWiki's own checks use it.
        $php = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
        $abilities = ['shell' => !Shell::isDisabled()];
        try {
            $checker = new VersionChecker(MW_VERSION, $php, get_loaded_extensions(), $abilities);
            $checker->setLoadedExtensionsAndSkins($credits);
            $errors = $checker->checkArray([$name => $requires]);
        } catch (UnexpectedValueException $exception) {
            $errors = [['msg' => "$name has invalid requirements: " . $exception->getMessage()]];
        }
        $errors === [] || Runner::error((string) $errors[0]['msg']);
    }

    /**
     * Downloads the URL into the file, or fails.
     */
    private function fetch(string $url, string $file, int $timeout): void
    {
        $failed = $this->download->toFile($url, $file, ['timeout' => $timeout]);
        $failed === null || Runner::error("'$url': $failed");
    }
}
