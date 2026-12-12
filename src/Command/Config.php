<?php

declare(strict_types=1);

namespace MwCli\Command;

use JsonException;
use MwCli\Command;
use MwCli\Formatter;
use MwCli\Runner;

/**
 * Shows the wiki's configuration.
 */
class Config extends Command
{
    private const GET_FORMATS = ['var_export', 'json'];
    private const JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_PARTIAL_OUTPUT_ON_ERROR;

    /**
     * Shows the value of one setting.
     *
     * Strings and numbers are printed as they are, other values as PHP code (var_export) or JSON.
     *
     * ## OPTIONS
     *
     * <name>
     * : Setting name, e.g. wgSitename, or Sitename without the wg prefix. Extensions with a
     * prefix of their own need it, e.g. smwgQEnabled.
     *
     * [--format=<format>]
     * : var_export or json. Default: var_export.
     *
     * ## EXAMPLES
     *
     *     mw config get Sitename
     *     mw config get wgGroupPermissions --format=json
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function get(array $args, array $assocArgs): void
    {
        $format = (string) ($assocArgs['format'] ?? 'var_export');
        if (!in_array($format, self::GET_FORMATS, true)) {
            Runner::error('Invalid format. Use one of: ' . implode(', ', self::GET_FORMATS) . '.');
        }
        $settings = self::settings();
        $name = array_key_exists($args[0], $settings) ? $args[0] : "wg{$args[0]}";
        if (!array_key_exists($name, $settings)) {
            Runner::error("Unknown setting '{$args[0]}'.");
        }
        $value = $settings[$name];
        Runner::line(match (true) {
            $format === 'json' => (string) json_encode($value, self::JSON),
            is_string($value), is_int($value), is_float($value) => (string) $value,
            default => var_export($value, true),
        });
    }

    /**
     * Lists the settings, sorted by name.
     *
     * Settings are the globals that LocalSettings.php, MediaWiki and its extensions set, such as
     * $wgSitename or Semantic MediaWiki's $smwgQEnabled; a few of them hold MediaWiki's state at
     * runtime instead. Arrays are shown as JSON in tables and CSV. Values are shown as they are,
     * passwords and secret keys included.
     *
     * ## OPTIONS
     *
     * [<filter>...]
     * : Only settings whose name contains one of these, ignoring case.
     *
     * [--strict]
     * : The name must match a filter exactly, with or without the wg prefix. Needs a filter.
     *
     * [--limit=<n>]
     * : List at most this many settings.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: key, value.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw config list
     *     mw config list Upload --field=key
     *     mw config list Sitename Server --strict
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        $strict = !empty($assocArgs['strict']);
        if ($strict && !$args) {
            Runner::error('--strict needs a filter.');
        }
        $filters = $strict
            ? [...$args, ...array_map(static fn (string $arg): string => "wg$arg", $args)]
            : array_map('strtolower', $args);
        $rows = [];
        foreach (self::settings() as $name => $value) {
            $matches = !$filters || ($strict
                ? in_array($name, $filters, true)
                : array_filter($filters, static fn (string $filter): bool
                    => str_contains(strtolower($name), $filter)));
            if ($matches) {
                $rows[] = ['key' => $name, 'value' => $value];
            }
        }
        // A wiki has a few thousand settings, so they are cut here.
        Formatter::items(array_slice($rows, 0, $limit), $assocArgs, ['key', 'value']);
    }

    /**
     * Sets a setting in LocalSettings.php.
     *
     * Updates the last top-level assignment to the setting, or adds one at the end of the file.
     *
     * ## OPTIONS
     *
     * <name>
     * : Setting name, e.g. wgSitename, or Sitename without the wg prefix. Extensions with a
     * prefix of their own need it, e.g. smwgQEnabled.
     *
     * <value>
     * : New value, written as a PHP string unless --json or --raw is passed.
     *
     * [--json]
     * : Decode <value> as JSON (for booleans, numbers, null, or arrays).
     *
     * [--raw]
     * : Write <value> as raw PHP code without quoting.
     *
     * ## EXAMPLES
     *
     *     mw config set Sitename 'My Wiki'
     *     mw config set EnableUploads true --json
     *     mw config set wgDefaultSkin vector
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function set(array $args, array $assocArgs): void
    {
        $json = !empty($assocArgs['json']);
        $raw = !empty($assocArgs['raw']);
        if ($json && $raw) {
            Runner::error('Pass --json or --raw, not both.');
        }
        $settings = self::settings();
        $name = array_key_exists($args[0], $settings) ? $args[0] : "wg{$args[0]}";
        if (!array_key_exists($name, $settings)) {
            Runner::error("Unknown setting '{$args[0]}'.");
        }
        $expr = self::formatValue($args[1], $json, $raw);
        self::updateFile(MW_CONFIG_FILE, $name, $expr);
        Runner::success("Set '$name'.");
    }

    /**
     * Updates or appends $name in a LocalSettings.php file.
     */
    public static function updateFile(string $file, string $name, string $expr): void
    {
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
        $contents = is_file($file) ? @file_get_contents($file) : false;
        if ($contents === false) {
            Runner::error("Can't write '$file'.");
        }
        $updated = self::rewrite($contents, $name, $expr);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
        @file_put_contents($file, $updated) !== false || Runner::error("Can't write '$file'.");
    }

    /**
     * Formats a CLI value as a PHP expression.
     */
    public static function formatValue(string $value, bool $json, bool $raw): string
    {
        if ($raw) {
            if (trim($value) === '') {
                Runner::error('Raw value cannot be empty.');
            }
            return $value;
        }
        if ($json) {
            try {
                $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                Runner::error("Invalid JSON: {$exception->getMessage()}.");
            }
            return var_export($decoded, true);
        }
        return var_export($value, true);
    }

    /**
     * Replaces the last top-level assignment to $name, or appends one.
     */
    public static function rewrite(string $contents, string $name, string $expr): string
    {
        $tokens = token_get_all($contents);
        $match = self::findAssignment($tokens, $name);
        $statement = "\$$name = $expr;";
        if ($match !== null) {
            return substr($contents, 0, $match[0]) . $statement . substr($contents, $match[1]);
        }
        $close = self::findCloseTag($tokens);
        if ($close !== null) {
            return substr($contents, 0, $close) . "$statement\n" . substr($contents, $close);
        }
        $prefix = $contents === '' || str_ends_with($contents, "\n") ? $contents : "$contents\n";
        return "$prefix$statement\n";
    }

    /**
     * Byte range [start, end] of the last top-level `$name = ...;` assignment.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @return array{0:int,1:int}|null
     */
    private static function findAssignment(array $tokens, string $name): ?array
    {
        $depth = 0;
        $offset = 0;
        $start = null;
        $match = null;
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $text = is_array($token) ? $token[1] : $token;
            if ($start !== null && $token === ';') {
                $match = [$start, $offset + 1];
                $start = null;
                $offset += strlen($text);
                continue;
            }
            if (
                is_array($token)
                && $token[0] === T_VARIABLE
                && $depth === 0
                && $token[1] === "\$$name"
                && self::nextNonTrivia($tokens, $i + 1) === '='
            ) {
                $start = $offset;
                $offset += strlen($text);
                continue;
            }
            $depth += self::braceDelta($token);
            $offset += strlen($text);
        }
        return $match;
    }

    /**
     * @param array{0:int,1:string,2:int}|string $token
     */
    private static function braceDelta(array|string $token): int
    {
        if ($token === '{') {
            return 1;
        }
        if ($token === '}') {
            return -1;
        }
        $open = [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES];
        return is_array($token) && in_array($token[0], $open, true) ? 1 : 0;
    }

    /**
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function nextNonTrivia(array $tokens, int $index): ?string
    {
        $count = count($tokens);
        for ($i = $index; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return is_array($token) ? $token[1] : $token;
            }
        }
        return null;
    }

    /**
     * Byte offset of a trailing `?>` close tag, if present.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function findCloseTag(array $tokens): ?int
    {
        $offset = 0;
        $close = null;
        foreach ($tokens as $token) {
            $text = is_array($token) ? $token[1] : $token;
            if (is_array($token) && $token[0] === T_CLOSE_TAG) {
                $close = $offset;
            }
            $offset += strlen($text);
        }
        return $close;
    }

    /**
     * The settings by global name, sorted: globals with a prefix that ends in g, such as wg,
     * smwg or eg, followed by a capital letter.
     *
     * @return array<string,mixed>
     */
    private static function settings(): array
    {
        $settings = [];
        foreach ($GLOBALS as $name => $value) {
            // Objects such as $wgUser and the hook handlers in $wgHooks aren't settings, as in
            // maintenance/getConfiguration.php.
            $setting = preg_match('/^[a-z]{0,4}g[A-Z]/', (string) $name) === 1;
            if ($setting && !is_object($value) && $name !== 'wgHooks') {
                $settings[(string) $name] = $value;
            }
        }
        ksort($settings);
        return $settings;
    }
}
