<?php

declare(strict_types=1);

namespace MwCli;

use Phar;
use Throwable;

final class PharUpdater
{
    private const RELEASES_URL = 'https://api.github.com/repos/tyrann0us/mw-cli/releases';
    private const MAX_REDIRECTS = 5;

    /**
     * @param array<string,string|bool> $assocArgs
     */
    public function update(string $pharPath, array $assocArgs): void
    {
        $releasesUrl = self::RELEASES_URL;
        $scope = self::updateScope($assocArgs);
        $releases = json_decode(self::fetch($releasesUrl), true);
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
        $checksum = self::fetch($target['checksum_url']);
        $archive = self::fetch($target['url']);
        self::verifyChecksum($archive, $checksum);
        self::replacePhar($pharPath, $archive);
        Runner::success("Updated mw to {$target['version']}.");
    }

    /**
     * Returns the single requested release scope, or null for the newest release.
     *
     * @param array<string,string|bool> $assocArgs
     */
    private static function updateScope(array $assocArgs): ?string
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

    private static function verifyChecksum(string $contents, string $checksumFile): void
    {
        if (!preg_match('/^([0-9a-fA-F]{64})(?:\s|$)/', trim($checksumFile), $match)) {
            Runner::error('Invalid SHA-256 checksum file.');
        }
        $expected = strtolower($match[1]);
        if (!hash_equals($expected, hash('sha256', $contents))) {
            Runner::error('Downloaded file does not match the SHA-256 checksum.');
        }
    }

    private static function assertHttpsUrl(string $url): void
    {
        if (
            !str_starts_with(strtolower($url), 'https://')
            || filter_var($url, FILTER_VALIDATE_URL) === false
        ) {
            Runner::error("Refusing non-HTTPS URL '$url'.");
        }
    }

    private static function replacePhar(string $pharPath, string $contents): void
    {
        $dir = dirname($pharPath);
        // Phar requires a recognized extension on the temporary archive.
        $tmpPath = $dir . '/.' . bin2hex(random_bytes(8)) . '.phar';
        try {
            if (
                !is_writable($pharPath)
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Report below.
                || @file_put_contents($tmpPath, $contents) !== strlen($contents)
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Report below.
                || !@chmod($tmpPath, fileperms($pharPath) & 0777)
            ) {
                Runner::error("Can't write '$pharPath'.");
            }
            try {
                new Phar($tmpPath);
            } catch (Throwable) {
                Runner::error('Downloaded file is not a valid phar archive.');
            }
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Report below.
            if (!@rename($tmpPath, $pharPath)) {
                Runner::error("Can't replace '$pharPath'.");
            }
        } finally {
            if (is_file($tmpPath)) {
                unlink($tmpPath);
            }
        }
    }

    private static function fetch(string $url, int $redirectsLeft = self::MAX_REDIRECTS): string
    {
        self::assertHttpsUrl($url);
        $context = stream_context_create([
            'http' => [
                'header' => "User-Agent: mw-cli\r\nAccept: application/vnd.github+json\r\n",
                'timeout' => 30,
                'follow_location' => 0,
            ],
        ]);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            Runner::error("Can't download '$url'.");
        }
        // Each HTTP stream owns its response headers, even across redirects.
        $headers = stream_get_meta_data($stream)['wrapper_data'];
        $redirect = self::redirectLocation($headers);
        if ($redirect !== null) {
            fclose($stream);
            if ($redirectsLeft <= 0) {
                Runner::error("Too many redirects while downloading '$url'.");
            }
            return self::fetch($redirect, $redirectsLeft - 1);
        }
        $body = stream_get_contents($stream);
        fclose($stream);
        if ($body === false || $body === '') {
            Runner::error("Can't download '$url'.");
        }
        return $body;
    }

    /**
     * @param string[] $headers
     */
    private static function redirectLocation(array $headers): ?string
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
}
