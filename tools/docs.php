<?php

/**
 * Writes the documentation site for GitHub Pages: the landing page from docs/index.md, and the
 * command reference as Markdown, one page per command, group and subcommand, from the same help
 * text `mw help` prints. The Just the Docs theme builds the navigation from each page's title
 * and parent.
 *
 * Usage: php tools/docs.php [<directory>]   (default: build/docs)
 */

declare(strict_types=1);

use MwCli\Command\Help;
use MwCli\Runner;

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'MwCli\\')) {
        require __DIR__ . '/../src/' . strtr(substr($class, 6), '\\', '/') . '.php';
    }
});

$dir = $argv[1] ?? __DIR__ . '/../build/docs';

// Exit code 1, so a broken build stops the docs workflow before anything is published.
$fail = static function (string $message): never {
    fwrite(STDERR, "$message\n");
    exit(1);
};
$mkdir = static function (string $path) use ($fail): void {
    is_dir($path) || @mkdir($path, 0777, true) || $fail("Can't create '$path'.");
};
$cli = new Runner([], sys_get_temp_dir(), null);

/**
 * The help for these words, as `mw help` prints it, split into its sections.
 *
 * @param string[] $words
 * @return array<string,string> Section title => body without the two-space indent.
 */
$sections = static function (array $words) use ($cli): array {
    $text = (new Help($cli))->page($words);
    $parts = preg_split('/^([A-Z][A-Z ]+)\n\n/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
    $sections = [];
    for ($i = 1; $i < count($parts); $i += 2) {
        $sections[$parts[$i]] = rtrim((string) preg_replace('/^  /m', '', $parts[$i + 1]));
    }
    return $sections;
};

// Prose may contain tokens like <regex>, which Markdown would read as HTML.
$escape = static fn (string $text): string => htmlspecialchars($text, ENT_NOQUOTES);

// A token at the start of a line with its indented description becomes a definition.
$definitions = static fn (string $body): string => preg_replace_callback(
    '/^(\S.*)\n((?:  .*\n?)+)/m',
    static fn (array $match): string => "`$match[1]`\n: "
        . $escape(trim((string) preg_replace('/\s+/', ' ', $match[2]))) . "\n",
    "$body\n"
) . "\n";

/**
 * The front matter: the title the navigation shows, and the parent's title, which places the
 * page under it. Titles are the whole command, so they are unique.
 *
 * @param string[] $words
 */
$frontMatter = static function (array $words): string {
    $title = $words ? 'mw ' . implode(' ', $words) : 'Commands';
    $parent = match (count($words)) {
        0 => null,
        1 => 'Commands',
        default => 'mw ' . implode(' ', array_slice($words, 0, -1)),
    };
    // JSON strings are valid YAML strings.
    $yaml = static fn (string $value): string
        => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $lines = ['---', 'title: ' . $yaml($title)];
    $lines[] = $parent === null ? 'nav_order: 2' : 'parent: ' . $yaml($parent);
    return implode("\n", [...$lines, '---']) . "\n\n";
};

/**
 * Links to the subcommands, relative to the page for these words.
 *
 * @param string[] $words
 */
$subcommands = static function (string $body, array $words) use ($escape): string {
    $list = '';
    // `mw help` lists each subcommand, or group of them, as one word.
    $base = $words ? end($words) : 'commands';
    foreach (explode("\n", $body) as $line) {
        // A group without a description in GROUPS has no summary.
        [$name, $summary] = array_pad(preg_split('/\s{2,}/', trim($line), 2) ?: [], 2, '');
        $summary = $summary === '' ? '' : ': ' . $escape($summary);
        $list .= "- [`$name`]($base/$name.html)$summary\n";
    }
    return ($words ? '## Subcommands' : '## Commands') . "\n\n$list\n";
};

/**
 * The page for these words.
 *
 * @param string[] $words
 */
$markdown = static function (array $words) use ($sections, $escape, $definitions, $subcommands): string {
    $help = $sections($words);
    // The theme shows the way up as breadcrumbs. The top page is "Commands", as in the navigation.
    $page = '# ' . ($words ? $help['NAME'] : 'Commands') . "\n\n";
    $page .= isset($help['DESCRIPTION']) ? $escape($help['DESCRIPTION']) . "\n\n" : '';
    $page .= "## Synopsis\n\n```\n{$help['SYNOPSIS']}\n```\n\n";
    $page .= isset($help['SUBCOMMANDS']) ? $subcommands($help['SUBCOMMANDS'], $words) : '';
    $page .= isset($help['OPTIONS']) ? "## Options\n\n" . $definitions($help['OPTIONS']) : '';
    $examples = preg_replace('/^  /m', '', $help['EXAMPLES'] ?? '');
    $page .= $examples ? "## Examples\n\n```console\n$examples\n```\n\n" : '';
    if (!$words) {
        return $page . "## Global parameters\n\n" . $definitions($help['GLOBAL PARAMETERS']);
    }
    return $page . 'Global parameters work with every command: see [Commands]('
        . str_repeat('../', count($words)) . "commands.html#global-parameters).\n";
};

// Every page: the top level, each command, each group and each subcommand.
$pages = [[]];
foreach ($cli->commands() as $name => $class) {
    $pages[] = [$name];
    if (method_exists($class, '__invoke')) {
        continue;
    }
    foreach (array_keys(Runner::groupSubcommands($class, [])) as $sub) {
        $subWords = explode(' ', $sub);
        for ($length = 1; $length <= count($subWords); $length++) {
            $pages[] = [$name, ...array_slice($subWords, 0, $length)];
        }
    }
}
$pages = array_unique($pages, SORT_REGULAR);

foreach ($pages as $words) {
    $file = $words ? "$dir/commands/" . implode('/', $words) . '.md' : "$dir/commands.md";
    $mkdir(dirname($file));
    // Raw, as Jekyll reads pages with front matter as Liquid templates, and help text such as
    // {{PAGENAME}} would vanish.
    $page = $frontMatter($words) . "{% raw %}\n" . $markdown($words) . "{% endraw %}\n";
    file_put_contents($file, $page) !== false || $fail("Can't write '$file'.");
}

// The hand-written part: the landing page, the theme's settings, the footer and custom styles.
$source = __DIR__ . '/../docs';
$files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)
);
foreach ($files as $file) {
    $target = $dir . substr((string) $file, strlen($source));
    $mkdir(dirname($target));
    copy((string) $file, $target) || $fail("Can't copy '$file'.");
}
echo 'Wrote ', count($pages), " reference pages to $dir\n";
