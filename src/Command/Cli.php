<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;
use MwCli\Formatter;
use MwCli\Runner;
use Phar;
use Throwable;

/**
 * Shows information about mw itself and updates the phar archive.
 */
class Cli extends Command
{
    public const NEEDS_WIKI = false;

    private const RELEASES_URL = 'https://api.github.com/repos/tyrann0us/mw-cli/releases';
    private const MAX_REDIRECTS = 5;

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
        // @codeCoverageIgnoreStart
        self::updateArchive($pharPath, $assocArgs, self::RELEASES_URL);
        // @codeCoverageIgnoreEnd
    }

    /**
     * Performs the release check, SHA-256 verification and atomic replacement of a phar file.
     *
     * @param array<string,string|bool> $assocArgs
     * @param (callable(string): string)|null $fetcher
     */
    public static function updateArchive(
        string $pharPath,
        array $assocArgs,
        string $releasesUrl,
        ?callable $fetcher = null
    ): void {

        $fetch = $fetcher ?? static fn (string $url): string => self::fetch($url);
        $scope = self::updateScope($assocArgs);
        $releases = json_decode($fetch($releasesUrl), true);
        if (!is_array($releases)) {
            Runner::error("Invalid release list from '$releasesUrl'.");
        }

        $current = Runner::VERSION;
        $target = self::selectRelease($releases, $current, $scope);
        if ($target === null) {
            Runner::success("mw $current is already up to date.");
            return;
        }

        Runner::confirm("Update mw from $current to {$target['version']}?", $assocArgs);
        $checksum = $fetch($target['checksum_url']);
        $archive = $fetch($target['url']);
        self::verifyChecksum($archive, $checksum);
        self::replacePhar($pharPath, $archive);
        Runner::success("Updated mw to {$target['version']}.");
    }

    /**
     * Returns the single requested release scope, or null for the newest release.
     *
     * @param array<string,string|bool> $assocArgs
     */
    public static function updateScope(array $assocArgs): ?string
    {
        $scopes = array_values(array_filter(
            ['patch', 'minor', 'major'],
            static fn (string $name): bool => !empty($assocArgs[$name])
        ));
        if (count($scopes) > 1) {
            Runner::error('Pass only one of --patch, --minor or --major.');
        }
        return $scopes[0] ?? null;
    }

    /**
     * Picks the newest compatible release containing mw.phar and mw.phar.sha256 HTTPS assets.
     *
     * @param array<mixed> $releases
     * @return array{version: string, url: string, checksum_url: string}|null
     */
    public static function selectRelease(
        array $releases,
        string $current,
        ?string $scope = null
    ): ?array {

        $best = null;
        $bestVersion = $current;
        foreach ($releases as $release) {
            $candidate = self::releaseAssets($release, $current, $scope);
            if ($candidate === null) {
                continue;
            }
            if (version_compare($candidate['version'], $bestVersion, '>')) {
                $bestVersion = $candidate['version'];
                $best = $candidate;
            }
        }
        return $best;
    }

    /**
     * Checks that the downloaded archive matches its published SHA-256 file.
     */
    public static function verifyChecksum(string $contents, string $checksumFile): void
    {
        if (!preg_match('/^([0-9a-fA-F]{64})(?:\s|$)/', trim($checksumFile), $match)) {
            Runner::error('Invalid SHA-256 checksum file.');
        }
        $expected = strtolower($match[1]);
        if (!hash_equals($expected, hash('sha256', $contents))) {
            Runner::error('Downloaded file does not match the SHA-256 checksum.');
        }
    }

    /**
     * Refuses any URL that is not a valid HTTPS URL.
     */
    public static function assertHttpsUrl(string $url): void
    {
        if (
            !str_starts_with(strtolower($url), 'https://')
            || filter_var($url, FILTER_VALIDATE_URL) === false
        ) {
            Runner::error("Refusing non-HTTPS URL '$url'.");
        }
    }

    /**
     * Atomically validates and replaces the phar file, cleaning up temp files on failure.
     */
    public static function replacePhar(string $pharPath, string $contents): void
    {
        $dir = dirname($pharPath);
        if (!is_writable($pharPath) || !is_writable($dir)) {
            Runner::error("Can't write '$pharPath'.");
        }
        // Keep the .phar suffix so new Phar() accepts the temp file for validation.
        $tmpPath = $dir . '/.' . bin2hex(random_bytes(4)) . '.phar';
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
        if (@file_put_contents($tmpPath, $contents) === false) {
            // @codeCoverageIgnoreStart
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- cleanup before failing.
            @unlink($tmpPath);
            Runner::error("Can't write '$pharPath'.");
            // @codeCoverageIgnoreEnd
        }
        $perms = fileperms($pharPath);
        if ($perms !== false) {
            chmod($tmpPath, $perms & 0777);
        }
        self::validatePhar($tmpPath);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
        if (!@rename($tmpPath, $pharPath)) {
            // @codeCoverageIgnoreStart
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- cleanup before failing.
            @unlink($tmpPath);
            Runner::error("Can't replace '$pharPath'.");
            // @codeCoverageIgnoreEnd
        }
    }

    /**
     * Downloads an HTTPS URL, re-checking HTTPS on every redirect hop.
     *
     * @param (callable(string): array{body: string|false, headers: string[]})|null $request
     */
    public static function fetch(
        string $url,
        int $redirectsLeft = self::MAX_REDIRECTS,
        ?callable $request = null
    ): string {

        self::assertHttpsUrl($url);
        $doRequest = $request ?? static fn (string $target): array => self::httpGet($target);
        $response = $doRequest($url);
        $redirect = self::redirectLocation($response['headers']);
        if ($redirect !== null) {
            if ($redirectsLeft <= 0) {
                Runner::error("Too many redirects while downloading '$url'.");
            }
            return self::fetch($redirect, $redirectsLeft - 1, $doRequest);
        }
        if ($response['body'] === false || $response['body'] === '') {
            Runner::error("Can't download '$url'.");
        }
        return $response['body'];
    }

    /**
     * Extracts the Location header from a 3xx HTTP response.
     *
     * @param string[] $headers
     */
    public static function redirectLocation(array $headers): ?string
    {
        $statusLine = $headers[0] ?? '';
        if (!preg_match('#^HTTP/\S+\s+3\d\d\b#', $statusLine)) {
            return null;
        }
        foreach ($headers as $header) {
            if (stripos($header, 'Location:') === 0) {
                return trim(substr($header, strlen('Location:')));
            }
        }
        return null;
    }

    private static function validatePhar(string $tmpPath): void
    {
        try {
            new Phar($tmpPath);
        } catch (Throwable) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- cleanup before failing.
            @unlink($tmpPath);
            Runner::error('Downloaded file is not a valid phar archive.');
        }
    }

    /**
     * @return array{version: string, url: string, checksum_url: string}|null
     */
    private static function releaseAssets(
        mixed $release,
        string $current,
        ?string $scope
    ): ?array {

        if (!is_array($release) || !empty($release['draft']) || !empty($release['prerelease'])) {
            return null;
        }
        $tag = $release['tag_name'] ?? null;
        if (!is_string($tag) || !preg_match('/^v?(\d+\.\d+\.\d+)$/', $tag, $match)) {
            return null;
        }
        $version = $match[1];
        if (!self::matchesScope($version, $current, $scope)) {
            return null;
        }
        return self::extractReleaseUrls($version, $release['assets'] ?? null);
    }

    private static function matchesScope(string $version, string $current, ?string $scope): bool
    {
        if ($scope === null) {
            return true;
        }
        [$curMajor, $curMinor] = array_map('intval', explode('.', $current));
        [$relMajor, $relMinor] = array_map('intval', explode('.', $version));

        return match ($scope) {
            'patch' => $relMajor === $curMajor && $relMinor === $curMinor,
            'minor' => $relMajor === $curMajor && $relMinor > $curMinor,
            default => $relMajor > $curMajor,
        };
    }

    /**
     * @return array{version: string, url: string, checksum_url: string}|null
     */
    private static function extractReleaseUrls(string $version, mixed $assets): ?array
    {
        if (!is_array($assets)) {
            return null;
        }
        $pharUrl = null;
        $checksumUrl = null;
        foreach ($assets as $asset) {
            $name = is_array($asset) ? ($asset['name'] ?? null) : null;
            $url = is_array($asset) ? ($asset['browser_download_url'] ?? null) : null;
            if (!is_string($url) || !str_starts_with(strtolower($url), 'https://')) {
                continue;
            }
            if ($name === 'mw.phar') {
                $pharUrl = $url;
            }
            if ($name === 'mw.phar.sha256') {
                $checksumUrl = $url;
            }
        }
        if ($pharUrl === null || $checksumUrl === null) {
            return null;
        }
        return ['version' => $version, 'url' => $pharUrl, 'checksum_url' => $checksumUrl];
    }

    /**
     * @return array{body: string|false, headers: string[]}
     *
     * @codeCoverageIgnore
     */
    private static function httpGet(string $url): array
    {
        $context = stream_context_create([
            'http' => [
                'header' => "User-Agent: mw-cli\r\nAccept: application/vnd.github+json\r\n",
                'timeout' => 30,
                'follow_location' => 0,
            ],
        ]);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
        $body = @file_get_contents($url, false, $context);
        // phpcs:ignore Syde.NamingConventions.VariableName.SnakeCaseVar -- PHP built-in variable.
        return ['body' => $body, 'headers' => $http_response_header];
    }
}
