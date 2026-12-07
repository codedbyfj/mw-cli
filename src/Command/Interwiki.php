<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\MainConfigNames;
use MediaWiki\Title\Title;
use MwCli\Command;
use MwCli\Formatter;
use MwCli\Runner;

/**
 * Lists, adds and removes interwiki prefixes.
 */
class Interwiki extends Command
{
    /**
     * Lists the interwiki prefixes, sorted by prefix.
     *
     * local says whether the other wiki belongs to this wiki's project, so that a URL such as
     * index.php?title=prefix:Page redirects there. trans says whether its pages can be
     * transcluded. api and wikiid are the other wiki's API URL and database ID, if known.
     *
     * ## OPTIONS
     *
     * [--local]
     * : Only list local prefixes. --no-local lists only the others.
     *
     * [--limit=<n>]
     * : List at most this many prefixes.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: prefix, url, api, wikiid, local, trans. Default: prefix,
     * url, local.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw interwiki list
     *     mw interwiki list --local --field=prefix
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        $prefixes = $this->services()->getInterwikiLookup()
            ->getAllPrefixes(isset($assocArgs['local']) ? (bool) $assocArgs['local'] : null);
        // Prefixes from $wgInterwikiCache come unsorted. A wiki has a few hundred prefixes at
        // most, so they are cut here, not in a query.
        $prefixes = array_column($prefixes, null, 'iw_prefix');
        ksort($prefixes, SORT_STRING);
        $rows = [];
        foreach (array_slice($prefixes, 0, $limit) as $row) {
            $rows[] = [
                'prefix' => $row['iw_prefix'],
                'url' => $row['iw_url'],
                'api' => $row['iw_api'] ?? '',
                'wikiid' => $row['iw_wikiid'] ?? '',
                'local' => (bool) ($row['iw_local'] ?? false),
                'trans' => (bool) ($row['iw_trans'] ?? false),
            ];
        }
        Formatter::items($rows, $assocArgs, ['prefix', 'url', 'local']);
    }

    /**
     * Adds an interwiki prefix.
     *
     * The prefix is stored in lowercase, as MediaWiki reads it. In the URL, $1 stands for the
     * page name, e.g. https://wiki.example.org/wiki/$1. Links with the prefix on existing pages
     * point to the other wiki once the page is parsed again.
     *
     * ## OPTIONS
     *
     * <prefix>
     * : The prefix, e.g. example for [[example:Some page]].
     *
     * <url>
     * : URL of the other wiki's pages, with $1 for the page name.
     *
     * [--api=<url>]
     * : URL of the other wiki's api.php.
     *
     * [--wikiid=<id>]
     * : Database ID of the other wiki, if it's in the same wiki family.
     *
     * [--local]
     * : The other wiki belongs to this wiki's project, so index.php?title=prefix:Page redirects
     * there.
     *
     * [--trans]
     * : Allow transcluding pages of the other wiki, if the wiki allows that at all.
     *
     * ## EXAMPLES
     *
     *     mw interwiki add example 'https://wiki.example.org/wiki/$1'
     *     mw interwiki add example 'https://wiki.example.org/wiki/$1' --local
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function add(array $args, array $assocArgs): void
    {
        $this->failIfNotWritable();
        $prefix = $this->newPrefix($args[0]);
        $url = trim($args[1]);
        $api = trim((string) ($assocArgs['api'] ?? ''));
        foreach (['URL' => $url] + array_filter(['--api URL' => $api]) as $what => $value) {
            if ($this->services()->getUrlUtils()->parse($value) === null) {
                Runner::error("Invalid $what '$value'.");
            }
        }
        $dbw = $this->services()->getConnectionProvider()->getPrimaryDatabase();
        $dbw->newInsertQueryBuilder()
            ->insertInto('interwiki')
            // An existing prefix stays as it is.
            ->ignore()
            ->row([
                'iw_prefix' => $prefix,
                'iw_url' => $url,
                'iw_api' => $api,
                'iw_wikiid' => (string) ($assocArgs['wikiid'] ?? ''),
                'iw_local' => empty($assocArgs['local']) ? 0 : 1,
                'iw_trans' => empty($assocArgs['trans']) ? 0 : 1,
            ])
            ->caller(__METHOD__)
            ->execute();
        if ($dbw->affectedRows() === 0) {
            Runner::error("Interwiki prefix '$prefix' already exists.");
        }
        $this->services()->getInterwikiLookup()->invalidateCache($prefix);
        Runner::success("Added interwiki prefix '$prefix'.");
    }

    /**
     * Removes interwiki prefixes. Asks first.
     *
     * Links with a removed prefix become links to pages of this wiki, on each page once it is
     * parsed again.
     *
     * ## OPTIONS
     *
     * <prefix>...
     * : One or more prefixes.
     *
     * [--yes]
     * : Remove without asking.
     *
     * ## EXAMPLES
     *
     *     mw interwiki remove example
     *     mw interwiki remove old1 old2 --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function remove(array $args, array $assocArgs): void
    {
        $this->failIfNotWritable();
        $names = array_map('trim', $args);
        $lowercase = array_map([$this, 'prefix'], $names);
        // Each prefix is looked up as typed, for rows stored in another case, and in lowercase.
        $existing = $this->existing([...$names, ...$lowercase]);
        $prefixes = $missing = [];
        foreach ($names as $i => $name) {
            $prefix = in_array($name, $existing, true) ? $name : $lowercase[$i];
            if (in_array($prefix, $existing, true)) {
                $prefixes[] = $prefix;
                continue;
            }
            $missing[] = $name;
        }
        $prefixes = array_values(array_unique($prefixes));
        $missing = array_values(array_unique($missing));
        if ($missing) {
            $list = self::quoted($missing);
            Runner::error(count($missing) === 1
                ? "Interwiki prefix $list doesn't exist."
                : "Interwiki prefixes $list don't exist.");
        }
        $question = count($prefixes) === 1
            ? "Remove interwiki prefix '$prefixes[0]'?"
            : 'Remove ' . count($prefixes) . ' interwiki prefixes?';
        Runner::confirm($question, $assocArgs);
        $this->services()->getConnectionProvider()->getPrimaryDatabase()->newDeleteQueryBuilder()
            ->deleteFrom('interwiki')
            ->where(['iw_prefix' => $prefixes])
            ->caller(__METHOD__)
            ->execute();
        foreach ($prefixes as $prefix) {
            // MediaWiki caches a prefix under its lowercase form.
            $this->services()->getInterwikiLookup()->invalidateCache($this->prefix($prefix));
            Runner::success("Removed interwiki prefix '$prefix'.");
        }
    }

    /**
     * Fails if the interwiki table can't be changed: the wiki is read-only, or it reads its
     * prefixes from $wgInterwikiCache instead.
     */
    private function failIfNotWritable(): void
    {
        // MediaWiki ignores a value that isn't an array, such as an old CDB file path.
        if (is_array($this->services()->getMainConfig()->get(MainConfigNames::InterwikiCache))) {
            Runner::error(
                'The wiki reads its interwiki prefixes from $wgInterwikiCache, not the database.'
            );
        }
        $this->failIfReadOnly();
    }

    /**
     * The prefix in lowercase, as MediaWiki reads it.
     */
    private function prefix(string $input): string
    {
        return $this->services()->getContentLanguage()->lc(trim($input));
    }

    /**
     * A new prefix in lowercase, or fails if it can't be one.
     */
    private function newPrefix(string $input): string
    {
        $prefix = $this->prefix($input);
        // Special:Interwiki allows the characters of titles except these. iw_prefix has 32 bytes.
        $chars = preg_replace('/[ :&=]/', '', Title::legalChars());
        if (!preg_match("/^[$chars]+$/D", $prefix) || strlen($prefix) > 32) {
            Runner::error("Invalid interwiki prefix '$input'.");
        }
        // A namespace name wins over a prefix, so the prefix would never be used.
        if ($this->services()->getContentLanguage()->getNsIndex($prefix) !== false) {
            Runner::error("Interwiki prefix '$prefix' is a namespace name.");
        }
        return $prefix;
    }

    /**
     * Those of the prefixes that are in the interwiki table.
     *
     * @param string[] $prefixes
     * @return string[]
     */
    private function existing(array $prefixes): array
    {
        return $this->services()->getConnectionProvider()->getPrimaryDatabase()
            ->newSelectQueryBuilder()
            ->select('iw_prefix')
            ->from('interwiki')
            ->where(['iw_prefix' => $prefixes])
            ->caller(__METHOD__)
            ->fetchFieldValues();
    }
}
