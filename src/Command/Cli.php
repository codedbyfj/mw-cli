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
     * Stays within the current major version unless --major is passed.
     *
     * ## OPTIONS
     *
     * [--major]
     * : Allow updating to a newer major version.
     *
     * [--yes]
     * : Update without asking.
     *
     * ## EXAMPLES
     *
     *     mw cli update
     *     mw cli update --major --yes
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
        $envUrl = getenv('MW_CLI_TEST_RELEASES_URL');
        $url = is_string($envUrl) && $envUrl !== '' ? $envUrl : self::RELEASES_URL;
        $releases = json_decode(self::fetch($url), true);
        if (!is_array($releases)) {
            Runner::error("Invalid release list from '$url'.");
        }
        $current = Runner::VERSION;
        $target = self::selectRelease($releases, $current, !empty($assocArgs['major']));
        if ($target === null) {
            Runner::success("mw $current is already up to date.");
            return;
        }
        Runner::confirm("Update mw from $current to {$target['version']}?", $assocArgs);
        self::replacePhar($pharPath, self::fetch($target['url']));
        Runner::success("Updated mw to {$target['version']}.");
    }

    /**
     * Picks the newest compatible release containing an mw.phar asset.
     *
     * @param array<mixed> $releases
     * @return array{version: string, url: string}|null
     */
    public static function selectRelease(array $releases, string $current, bool $allowMajor): ?array
    {
        $currentMajor = explode('.', $current)[0];
        $bestVersion = $current;
        $bestUrl = null;
        foreach ($releases as $release) {
            $candidate = self::releaseAsset($release, $currentMajor, $allowMajor);
            if ($candidate !== null && version_compare($candidate['version'], $bestVersion, '>')) {
                $bestVersion = $candidate['version'];
                $bestUrl = $candidate['url'];
            }
        }
        return $bestUrl === null ? null : ['version' => $bestVersion, 'url' => $bestUrl];
    }

    /**
     * @return array{version: string, url: string}|null
     */
    private static function releaseAsset(
        mixed $release,
        string $currentMajor,
        bool $allowMajor
    ): ?array {

        if (!is_array($release) || !empty($release['draft']) || !empty($release['prerelease'])) {
            return null;
        }
        $tag = $release['tag_name'] ?? null;
        if (!is_string($tag) || !preg_match('/^v?(\d+\.\d+\.\d+)$/', $tag, $match)) {
            return null;
        }
        $version = $match[1];
        if (!$allowMajor && explode('.', $version)[0] !== $currentMajor) {
            return null;
        }
        foreach (is_array($release['assets'] ?? null) ? $release['assets'] : [] as $asset) {
            $isPhar = is_array($asset)
                && ($asset['name'] ?? null) === 'mw.phar'
                && is_string($asset['browser_download_url'] ?? null);
            if ($isPhar) {
                return ['version' => $version, 'url' => $asset['browser_download_url']];
            }
        }
        return null;
    }

    private static function fetch(string $url): string
    {
        $context = stream_context_create([
            'http' => [
                'header' => "User-Agent: mw-cli\r\nAccept: application/vnd.github+json\r\n",
                'timeout' => 30,
                'follow_location' => 1,
            ],
        ]);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
        $body = @file_get_contents($url, false, $context);
        if ($body === false || $body === '') {
            Runner::error("Can't download '$url'.");
        }
        return $body;
    }

    private static function replacePhar(string $pharPath, string $contents): void
    {
        $dir = dirname($pharPath);
        if (!is_writable($pharPath) || !is_writable($dir)) {
            Runner::error("Can't write '$pharPath'.");
        }
        // Keep the .phar suffix so new Phar() accepts the temp file for validation.
        $tmpPath = $dir . '/.' . bin2hex(random_bytes(4)) . '.phar';
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
        if (@file_put_contents($tmpPath, $contents) === false) {
            Runner::error("Can't write '$pharPath'.");
        }
        $perms = fileperms($pharPath);
        if ($perms !== false) {
            chmod($tmpPath, $perms & 0777);
        }
        try {
            new Phar($tmpPath);
        } catch (Throwable) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- cleanup before failing.
            @unlink($tmpPath);
            Runner::error('Downloaded file is not a valid phar archive.');
        }
        if (!rename($tmpPath, $pharPath)) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- cleanup before failing.
            @unlink($tmpPath);
            Runner::error("Can't replace '$pharPath'.");
        }
    }
}
