<?php

declare(strict_types=1);

namespace MwCli;

use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Registration\VersionChecker;
use MediaWiki\Shell\Shell;
use MwCli\Command\Config;
use PharData;
use PharException;
use UnexpectedValueException;

/**
 * Installs extensions or skins, for `mw extension install` and `mw skin install`, from the
 * tarballs that mediawiki.org's ExtensionDistributor offers for each branch.
 */
final class ExtensionInstaller
{
    // The API module is marked internal, but it is what Special:ExtensionDistributor uses.
    private const API = 'https://www.mediawiki.org/w/api.php';

    /**
     * @param bool $skins Skins (skin.json, wfLoadSkin) rather than extensions.
     * @param string $directory Where they are installed.
     */
    private function __construct(
        private readonly HttpRequestFactory $http,
        private readonly ExtensionRegistry $registry,
        private readonly bool $skins,
        private readonly string $directory
    ) {
    }

    public static function extensions(
        HttpRequestFactory $http,
        ExtensionRegistry $registry,
        string $directory
    ): self {

        return new self($http, $registry, false, $directory);
    }

    public static function skins(
        HttpRequestFactory $http,
        ExtensionRegistry $registry,
        string $directory
    ): self {

        return new self($http, $registry, true, $directory);
    }

    /**
     * Installs the named ones from the branch, by default the one of the installed MediaWiki,
     * and with $activate loads them in $settings. Everything is downloaded and checked before
     * the first one is moved into the directory.
     *
     * @param string[] $names
     */
    public function install(
        array $names,
        ?string $branch,
        bool $force,
        bool $activate,
        string $settings
    ): void {

        $names = array_values(array_unique($names));
        $this->checkTargets($names, $force);
        $activate && !is_writable($settings) && Runner::error("Can't write '$settings'.");
        $branch ??= self::defaultBranch();
        $urls = $this->downloads($names, $branch);

        $random = bin2hex(random_bytes(4));
        $staging = "$this->directory/.mw-install-$random";
        @mkdir($staging, 0755) || Runner::error("Can't create '$staging'.");
        $manifests = [];
        $moves = [];
        try {
            foreach ($names as $name) {
                Runner::progress("Downloading '$name' ($branch) from {$urls[$name]}.");
                $manifests[$name] = $this->unpack($name, $urls[$name], $staging);
            }
            // Active ones run the new code with the next request, like those --activate loads.
            $isLive = fn (array $manifest, string $name): bool
                => $activate || $this->isLoaded($name, $manifest);
            $live = array_filter($manifests, $isLive, ARRAY_FILTER_USE_BOTH);
            $this->checkDependencies($live);
            $update = $activate ? $this->settingsUpdate($manifests, $settings) : null;
            $moves = $this->putInPlace($names, "$staging/new", $random, $settings, $update);
        } finally {
            Package::removeDir($staging);
        }
        foreach ($names as $name) {
            Runner::success("Installed {$this->kind()} '$name' ($branch).");
        }
        $activate && $this->activate($manifests);
        $kind = ucfirst($this->kind());
        foreach ($live as $name => $manifest) {
            // Extensions add their tables through this hook, which update.php runs.
            isset($manifest['Hooks']['LoadExtensionSchemaUpdates']) && Runner::warning(
                "$kind '$name' may need database changes: run 'mw core update-db'."
            );
        }
        foreach ($moves as [, $old]) {
            Package::removeDir($old);
            is_dir($old) && Runner::warning("Can't remove all of '$old'.");
        }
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
            $valid = preg_match('/^[A-Za-z0-9][\w.-]*$/', $name) === 1;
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
        return $this->registry->isLoaded(self::registeredName($name, $manifest));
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
    private function downloads(array $names, string $branch): array
    {
        $kind = $this->kind();
        $query = http_build_query([
            'action' => 'query',
            'list' => 'extdistbranches',
            ($this->skins ? 'edbskins' : 'edbexts') => implode('|', $names),
            'format' => 'json',
            'formatversion' => 2,
        ]);
        $json = json_decode($this->fetch(self::API . "?$query", 25), true);
        is_array($json) || Runner::error("Can't look up the downloads at mediawiki.org.");
        $found = $json['query']['extdistbranches'][$this->skins ? 'skins' : 'extensions'] ?? [];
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
     * Downloads and extracts the tarball into $staging/new/<name>, checks it, and returns its
     * manifest.
     *
     * @return array<string,mixed>
     */
    private function unpack(string $name, string $url, string $staging): array
    {
        $kind = $this->kind();
        // A large tarball over a slow line takes longer than the default timeout.
        $tarball = $this->fetch($url, 300);
        // PharData tells the format by the extension.
        $file = "$staging/$name.tar.gz";
        $wrote = file_put_contents($file, $tarball) === strlen($tarball);
        $wrote || Runner::error("Can't write '$file'.");
        try {
            (new PharData($file))->extractTo("$staging/new-$name");
        } catch (UnexpectedValueException | PharException $exception) {
            Runner::error("Can't extract '$url': " . rtrim($exception->getMessage(), '.') . '.');
        }
        $manifest = "$name/" . ($this->skins ? 'skin.json' : 'extension.json');
        $json = json_decode((string) @file_get_contents("$staging/new-$name/$manifest"), true);
        is_array($json) || Runner::error("The download of $kind '$name' has no valid $manifest.");

        // MediaWiki and PHP are checked here. The extensions and skins it needs, and abilities
        // such as ability-shell, matter once it is loaded; checkDependencies() checks them then.
        $requires = is_array($json['requires'] ?? null) ? $json['requires'] : [];
        $platform = array_filter(
            (array) ($requires['platform'] ?? []),
            static fn (string $key): bool => $key === 'php' || str_starts_with($key, 'ext-'),
            ARRAY_FILTER_USE_KEY
        );
        $core = array_intersect_key($requires, ['MediaWiki' => true]);
        $platform === [] || $core['platform'] = $platform;
        self::checkRequirements($name, $core);
        @mkdir("$staging/new", 0755);
        $moved = rename("$staging/new-$name/$name", "$staging/new/$name");
        $moved || Runner::error("Can't move '$name' in '$staging'.");
        return $json;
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
     * The body of the URL. Anything but 200 fails, a redirect too: MediaWiki's client doesn't
     * follow it and would return the body of the redirect.
     */
    private function fetch(string $url, int $timeout): string
    {
        $request = $this->http->create($url, ['timeout' => $timeout], __METHOD__);
        $request->execute();
        $code = $request->getStatus();
        $code === 200 || Runner::error("Can't download '$url' (HTTP status $code).");
        return (string) $request->getContent();
    }
}
