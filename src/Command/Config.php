<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;
use MwCli\Formatter;
use MwCli\Runner;

/**
 * Shows and updates the wiki's configuration.
 */
class Config extends Command
{
    private const GET_FORMATS = ['var_export', 'json'];
    private const PLACEMENTS = ['before', 'after'];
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
     * Updates the setting in place when safe, or adds a new line at the end (or at `--anchor`).
     *
     * ## OPTIONS
     *
     * <name>
     * : Setting name, e.g. wgSitename, or Sitename without the wg prefix. Extensions with a
     * prefix of their own need it, e.g. smwgQEnabled.
     *
     * <value>
     * : New value, written as a PHP string unless --raw is passed.
     *
     * [--raw]
     * : Write <value> as raw PHP code without quoting (for booleans, numbers, null, arrays).
     *
     * [--anchor=<text>]
     * : Literal text matching a single line where a newly added setting is placed.
     *
     * [--placement=<placement>]
     * : Where to place the setting relative to --anchor: before or after. Default: after.
     *
     * ## EXAMPLES
     *
     *     mw config set Sitename 'My Wiki'
     *     mw config set EnableUploads true --raw
     *     mw config set EnotifMinorEdits true --raw --anchor='$wgEnotifWatchlist = true;'
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function set(array $args, array $assocArgs): void
    {
        $raw = !empty($assocArgs['raw']);
        $anchor = isset($assocArgs['anchor']) ? (string) $assocArgs['anchor'] : null;
        if ($anchor === null && isset($assocArgs['placement'])) {
            Runner::error('--placement needs --anchor.');
        }
        $placement = (string) ($assocArgs['placement'] ?? 'after');
        if (!in_array($placement, self::PLACEMENTS, true)) {
            $valid = implode(', ', self::PLACEMENTS);
            Runner::error("Invalid placement '$placement'. Use one of: $valid.");
        }
        $settings = self::settings();
        $name = array_key_exists($args[0], $settings) ? $args[0] : "wg{$args[0]}";
        if (!array_key_exists($name, $settings)) {
            Runner::error("Unknown setting '{$args[0]}'.");
        }
        $expr = self::formatValue($args[1], $raw);
        $file = MW_CONFIG_FILE;
        $added = self::updateFile($file, $name, $expr, $anchor, $placement);
        $base = basename($file);
        Runner::success($added ? "Added '$name' to $base." : "Updated '$name' in $base.");
    }

    /**
     * Updates or appends $name in a LocalSettings.php file, checking syntax before writing it.
     */
    public static function updateFile(
        string $file,
        string $name,
        string $expr,
        ?string $anchor = null,
        string $placement = 'after'
    ): bool {

        if (!str_ends_with(strtolower($file), '.php')) {
            Runner::error("Can't update '$file': only PHP settings files are supported.");
        }
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
        $contents = is_file($file) ? @file_get_contents($file) : false;
        if ($contents === false) {
            Runner::error("Can't read '$file'.");
        }
        [$updated, $added] = self::rewrite($contents, $name, $expr, $anchor, $placement);
        function_exists('exec') || Runner::error("Can't check syntax: exec() is disabled.");
        $tmp = tempnam(sys_get_temp_dir(), 'mw');
        $wrote = $tmp !== false && file_put_contents($tmp, $updated) !== false;
        $wrote || Runner::error("Can't write '$file'.");
        $output = [];
        $code = 0;
        $cmd = escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg((string) $tmp) . ' 2>&1';
        exec($cmd, $output, $code);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- cleanup before failing or writing.
        @unlink((string) $tmp);
        if ($code !== 0) {
            Runner::error(trim(implode("\n", $output)));
        }
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
        $saved = @file_put_contents($file, $updated, LOCK_EX) !== false;
        $saved || Runner::error("Can't write '$file'.");
        return $added;
    }

    /**
     * Formats a CLI value as a PHP expression.
     */
    public static function formatValue(string $value, bool $raw): string
    {
        if ($raw) {
            if (trim($value) === '') {
                Runner::error('Raw value cannot be empty.');
            }
            return $value;
        }
        return var_export($value, true);
    }

    /**
     * Replaces the last safe top-level assignment to $name, or appends one.
     *
     * @return array{0:string,1:bool} Updated contents and whether a new line was added.
     */
    public static function rewrite(
        string $contents,
        string $name,
        string $expr,
        ?string $anchor = null,
        string $placement = 'after'
    ): array {

        $tokens = token_get_all($contents);
        $match = self::findAssignment($tokens, $name);
        $statement = "\$$name = $expr;";
        if ($match !== null && self::canReplace($tokens, $match[2], $match[3], $name)) {
            $suffix = $match[4] ? ' ' : '';
            $updated = substr($contents, 0, $match[0]) . $statement . $suffix;
            return [$updated . substr($contents, $match[1]), false];
        }
        if ($anchor !== null) {
            $updated = self::insertAtAnchor(
                $contents,
                $tokens,
                $name,
                $statement,
                $anchor,
                $placement
            );
            return [$updated, true];
        }
        $close = self::findCloseTag($tokens);
        if ($close !== null) {
            $updated = substr($contents, 0, $close) . "$statement\n" . substr($contents, $close);
            return [$updated, true];
        }
        $prefix = $contents === '' || str_ends_with($contents, "\n") ? $contents : "$contents\n";
        return ["$prefix$statement\n", true];
    }

    /**
     * Byte range, token indices, and close-tag flag of the last top-level `$name = ...;`
     * assignment.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @return array{0:int,1:int,2:int,3:int,4:bool}|null
     */
    private static function findAssignment(array $tokens, string $name): ?array
    {
        $depths = self::tokenDepths($tokens);
        $offset = 0;
        $start = null;
        $startToken = 0;
        $match = null;
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $text = is_array($token) ? $token[1] : $token;
            $depth = $depths[$i];
            if ($start !== null && $depth === 0 && $token === ';') {
                $match = [$start, $offset + 1, $startToken, $i, false];
                $start = null;
            } elseif ($start !== null && $depth === 0 && is_array($token) && $token[0] === T_CLOSE_TAG) {
                $match = [$start, $offset, $startToken, $i - 1, true];
                $start = null;
            } elseif (
                is_array($token)
                && $token[0] === T_VARIABLE
                && $depth === 0
                && $token[1] === "\$$name"
                && self::nonTrivia($tokens, $i + 1) === '='
            ) {
                $start = $offset;
                $startToken = $i;
            }
            $offset += strlen($text);
        }
        return $match;
    }

    /**
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function canReplace(array $tokens, int $startToken, int $endToken, string $name): bool
    {
        $prev = self::nonTrivia($tokens, $startToken - 1, -1);
        if ($prev !== ';' && $prev !== '}' && (!is_array($prev) || $prev[0] !== T_OPEN_TAG)) {
            return false;
        }
        return !self::hasWriteAfter($tokens, $endToken + 1, $name);
    }

    /**
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function insertAtAnchor(
        string $contents,
        array $tokens,
        string $name,
        string $statement,
        string $anchor,
        string $placement
    ): string {

        $lines = preg_split('/(?<=\n)/', $contents) ?: [];
        $matched = [];
        $offset = 0;
        foreach ($lines as $line) {
            if ($anchor !== '' && str_contains($line, $anchor)) {
                $matched[] = [$offset, $offset + strlen($line)];
            }
            $offset += strlen($line);
        }
        if (!$matched) {
            Runner::error("Anchor '$anchor' not found.");
        }
        if (count($matched) > 1) {
            Runner::error("Anchor '$anchor' matched multiple lines.");
        }
        $insertAt = $placement === 'before' ? $matched[0][0] : $matched[0][1];
        $tokenIndex = self::statementBoundaryAt($tokens, $insertAt);
        if ($tokenIndex === null) {
            Runner::error("Anchor '$anchor' is not at a top-level statement boundary.");
        }
        if (self::hasWriteAfter($tokens, $tokenIndex, $name)) {
            Runner::error("Setting '$name' is written later in the file.");
        }
        $before = substr($contents, 0, $insertAt);
        $prefix = $before === '' || str_ends_with($before, "\n") ? '' : "\n";
        return "$before$prefix$statement\n" . substr($contents, $insertAt);
    }

    /**
     * Token index at $byteOffset if it is in PHP code at depth 0 after `;`, `}`, or `<?php`.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function statementBoundaryAt(array $tokens, int $byteOffset): ?int
    {
        $depths = self::tokenDepths($tokens);
        $offset = 0;
        $inPhp = false;
        foreach ($tokens as $i => $token) {
            $len = strlen(is_array($token) ? $token[1] : $token);
            if ($offset + $len > $byteOffset) {
                $isWhitespace = is_array($token) && $token[0] === T_WHITESPACE;
                $atBoundary = $byteOffset === $offset || $isWhitespace;
                return $atBoundary && $inPhp && $depths[$i] === 0
                    && self::isBoundaryToken(self::nonTrivia($tokens, $i - 1, -1))
                    ? $i
                    : null;
            }
            $inPhp = self::phpTagState($token, $inPhp);
            $offset += $len;
        }
        $count = count($tokens);
        return $offset === $byteOffset && $inPhp
            && self::isBoundaryToken(self::nonTrivia($tokens, $count - 1, -1))
            ? $count
            : null;
    }

    /**
     * @param array{0:int,1:string,2:int}|string $token
     */
    private static function phpTagState(array|string $token, bool $inPhp): bool
    {
        if (!is_array($token)) {
            return $inPhp;
        }
        return match ($token[0]) {
            T_OPEN_TAG => true,
            T_CLOSE_TAG => false,
            default => $inPhp,
        };
    }

    /**
     * @param array{0:int,1:string,2:int}|string|null $token
     */
    private static function isBoundaryToken(array|string|null $token): bool
    {
        return $token === ';' || $token === '}' || (is_array($token) && $token[0] === T_OPEN_TAG);
    }

    /**
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function hasWriteAfter(array $tokens, int $fromIndex, string $name): bool
    {
        $assign = [
            T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL, T_CONCAT_EQUAL,
            T_MOD_EQUAL, T_AND_EQUAL, T_OR_EQUAL, T_XOR_EQUAL, T_SL_EQUAL,
            T_SR_EQUAL, T_POW_EQUAL, T_COALESCE_EQUAL, T_INC, T_DEC,
        ];
        $count = count($tokens);
        for ($i = $fromIndex; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_VARIABLE || $token[1] !== "\$$name") {
                continue;
            }
            $prev = self::nonTrivia($tokens, $i - 1, -1);
            if (is_array($prev) && in_array($prev[0], [T_INC, T_DEC], true)) {
                return true;
            }
            $next = self::tokenAfterSubscripts($tokens, $i + 1);
            if ($next === '=' || (is_array($next) && in_array($next[0], $assign, true))) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @return array{0:int,1:string,2:int}|string|null
     */
    private static function tokenAfterSubscripts(array $tokens, int $index): array|string|null
    {
        $count = count($tokens);
        $brackets = 0;
        for ($i = $index; $i < $count; $i++) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if ($token === '[') {
                $brackets++;
                continue;
            }
            if ($brackets > 0) {
                $brackets -= $token === ']' ? 1 : 0;
                continue;
            }
            return $token;
        }
        return null;
    }

    /**
     * Brace and alternative-syntax nesting depth before each token.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @return int[]
     */
    private static function tokenDepths(array $tokens): array
    {
        $altClosers = [T_ENDIF, T_ENDWHILE, T_ENDFOR, T_ENDFOREACH, T_ENDSWITCH];
        $depth = 0;
        $altStage = 0;
        $parens = 0;
        $depths = [];

        foreach ($tokens as $i => $token) {
            $depth -= is_array($token) && in_array($token[0], $altClosers, true) ? 1 : 0;
            $depths[$i] = $depth;
            $depth += self::braceDelta($token);
            [$altStage, $parens, $altDelta] = self::altState($token, $altStage, $parens);
            $depth += $altDelta;
        }
        return $depths;
    }

    /**
     * @param array{0:int,1:string,2:int}|string $token
     * @return array{0:int,1:int,2:int}
     */
    private static function altState(array|string $token, int $stage, int $parens): array
    {
        $altOpeners = [T_IF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH];
        if (is_array($token) && in_array($token[0], $altOpeners, true)) {
            return [1, 0, 0];
        }
        if ($stage === 0) {
            return [0, $parens, 0];
        }
        if ($stage === 3) {
            return $token === ':' ? [0, 0, 1] : [self::isTrivia($token) ? 3 : 0, 0, 0];
        }
        $parens += $token === '(' ? 1 : ($token === ')' ? -1 : 0);
        $next = $token === '(' ? 2 : ($stage === 2 && $parens === 0 ? 3 : $stage);
        return [$next, $parens, 0];
    }

    /**
     * @param array{0:int,1:string,2:int}|string $token
     */
    private static function isTrivia(array|string $token): bool
    {
        return is_array($token)
            && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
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
     * @return array{0:int,1:string,2:int}|string|null
     */
    private static function nonTrivia(array $tokens, int $index, int $step = 1): array|string|null
    {
        for ($i = $index; isset($tokens[$i]); $i += $step) {
            $token = $tokens[$i];
            if (!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $token;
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
