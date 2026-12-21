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
    private const ASSIGNMENTS = [
        T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL, T_CONCAT_EQUAL,
        T_MOD_EQUAL, T_AND_EQUAL, T_OR_EQUAL, T_XOR_EQUAL, T_SL_EQUAL,
        T_SR_EQUAL, T_POW_EQUAL, T_COALESCE_EQUAL, T_INC, T_DEC,
    ];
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
     *
     * The syntax check runs on a private temp file. A copy next to the settings file would sit
     * in the web root with the database password. The checked contents are then written over
     * the original in place, because rename() would replace its owner, group and symlink, and
     * the web server might not be able to read the new file.
     */
    public static function updateFile(
        string $file,
        string $name,
        string $expr,
        ?string $anchor = null,
        string $placement = 'after'
    ): bool {

        $contents = self::read($file);
        [$updated, $added] = self::rewrite($contents, $name, $expr, $anchor, $placement);
        self::checkSyntax($updated);
        self::write($file, $contents, $updated);
        return $added;
    }

    /**
     * The contents of a LocalSettings.php file, and the contents with the statements added as
     * lines at the end of its code, checked as updateFile() checks them. write() saves them.
     *
     * @param list<string> $statements
     * @return array{0:string,1:string}
     */
    public static function withStatements(string $file, array $statements): array
    {
        $contents = self::read($file);
        $tokens = token_get_all($contents);
        $insertAt = self::endOfCode($tokens);
        $atBoundary = self::statementBoundaryAt($tokens, $insertAt) !== null;
        $atBoundary || Runner::error("The end of '$file' is not at a statement boundary.");
        $updated = self::insertLine($contents, $insertAt, implode("\n", $statements));
        self::checkSyntax($updated);
        return [$contents, $updated];
    }

    private static function read(string $file): string
    {
        if (!str_ends_with(strtolower($file), '.php')) {
            Runner::error("Can't update '$file': only PHP settings files are supported.");
        }
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
        $contents = is_file($file) ? @file_get_contents($file) : false;
        if ($contents === false) {
            Runner::error("Can't read '$file'.");
        }
        return $contents;
    }

    /**
     * Fails if the contents of a settings file aren't valid PHP.
     */
    private static function checkSyntax(string $updated): void
    {
        function_exists('exec') || Runner::error("Can't check syntax: exec() is disabled.");
        $tmpDir = sys_get_temp_dir();
        $tmp = (string) tempnam($tmpDir, 'mw');
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
        $wrote = $tmp !== '' && @file_put_contents($tmp, $updated) !== false;
        $output = [];
        $code = 1;
        $cmd = escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($tmp) . ' 2>&1';
        $wrote && exec($cmd, $output, $code);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the copy holds secrets; remove it first.
        @unlink($tmp);
        $wrote || Runner::error("Can't write a temporary file in '$tmpDir'.");
        $code === 0 || Runner::error(trim(implode("\n", $output)));
    }

    /**
     * Writes $updated over $file, which holds $contents.
     */
    public static function write(string $file, string $contents, string $updated): void
    {
        // A write that fails halfway leaves the file cut off, so the original goes back.
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
        $saved = @file_put_contents($file, $updated, LOCK_EX) === strlen($updated);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort; the error follows.
        $saved || @file_put_contents($file, $contents, LOCK_EX);
        $saved || Runner::error("Can't write '$file'.");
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
            // `php -l` passes an undefined constant such as `yes`, which would then stop every
            // request and `mw` itself. Running the value to check it would run it in `mw`'s
            // context, which differs from LocalSettings.php's (__DIR__, extension defaults that
            // aren't loaded yet at that line), so valid values would fail and broken ones pass.
            // ponytail: only a bare word is checked; a longer expression is deliberate PHP.
            // Magic constants such as __DIR__ aren't defined() but are valid.
            $word = trim($value);
            if (preg_match('/^(?!__)[A-Za-z_]\w*$/', $word) === 1 && !defined($word)) {
                Runner::error("Undefined constant '$word'. Leave out --raw for a string.");
            }
            return $value;
        }
        return var_export($value, true);
    }

    /**
     * Replaces the last safe top-level assignment to $name, or appends one.
     *
     * The assignment is replaced in place only if canReplace() says the new value will be the
     * one that applies. Otherwise the new line goes at the end of the code, before a final
     * `?>`, or next to the line $anchor matches, and only between two top-level statements,
     * so that it isn't inside a block, closure, comment or HTML. "Top level" counts braces and
     * alternative syntax (`if: … endif;`).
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
        $insertAt = $anchor === null
            ? self::endOfCode($tokens)
            : self::anchorOffset($contents, $anchor, $placement);
        $tokenIndex = self::statementBoundaryAt($tokens, $insertAt);
        if ($tokenIndex === null) {
            Runner::error(
                $anchor === null
                    ? 'The end of the file is not at a top-level statement boundary. Use --anchor.'
                    : "Anchor '$anchor' is not at a top-level statement boundary."
            );
        }
        if (self::hasWriteAfter($tokens, $tokenIndex, $name)) {
            Runner::error("Setting '$name' is written later in the file.");
        }
        return [self::insertLine($contents, $insertAt, $statement), true];
    }

    /**
     * $contents with $statement as a line of its own at $insertAt.
     */
    private static function insertLine(string $contents, int $insertAt, string $statement): string
    {
        $before = substr($contents, 0, $insertAt);
        $prefix = $before === '' || str_ends_with($before, "\n") ? '' : "\n";
        return "$before$prefix$statement\n" . substr($contents, $insertAt);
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
     * Whether replacing the assignment keeps the new value in effect: the statement before it
     * has ended (so it isn't the body of an `if` without braces), it assigns nothing else, and
     * no later line writes $name. Reads don't count, e.g. `$wgResourceBasePath = $wgScriptPath;`
     * in the installer's LocalSettings.php.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function canReplace(array $tokens, int $startToken, int $endToken, string $name): bool
    {
        if (!self::isBoundaryToken(self::nonTrivia($tokens, $startToken - 1, -1))) {
            return false;
        }
        // A chained `$wgA = $wgB = 1;` would lose the assignment to $wgB.
        $assignments = 0;
        for ($i = $startToken; $i <= $endToken; $i++) {
            $assignments += self::isAssignment($tokens[$i]) ? 1 : 0;
        }
        return $assignments === 1 && !self::hasWriteAfter($tokens, $endToken + 1, $name);
    }

    /**
     * Byte offset before or after the one line that contains $anchor.
     */
    private static function anchorOffset(string $contents, string $anchor, string $placement): int
    {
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
        return $placement === 'before' ? $matched[0][0] : $matched[0][1];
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
            if ($next !== null && self::isAssignment($next)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array{0:int,1:string,2:int}|string $token
     */
    private static function isAssignment(array|string $token): bool
    {
        return $token === '=' || (is_array($token) && in_array($token[0], self::ASSIGNMENTS, true));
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
            if (self::isTrivia($token)) {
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
            if (!self::isTrivia($tokens[$i])) {
                return $tokens[$i];
            }
        }
        return null;
    }

    /**
     * Byte offset where the PHP code ends: before a final `?>` with only HTML after it, or
     * the end of the file.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function endOfCode(array $tokens): int
    {
        $offset = 0;
        $close = null;
        foreach ($tokens as $token) {
            $type = is_array($token) ? $token[0] : null;
            $close = match ($type) {
                T_CLOSE_TAG => $offset,
                T_OPEN_TAG => null,
                default => $close,
            };
            $offset += strlen(is_array($token) ? $token[1] : $token);
        }
        return $close ?? $offset;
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
