<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\Language\Language;
use MwCli\Command;
use MwCli\Formatter;
use MwCli\Runner;

/**
 * Reads, changes and lists the wiki's interface messages.
 */
class Message extends Command
{
    /**
     * Prints the text of a message: the wiki's own version, or MediaWiki's default.
     *
     * Without a language, the text is in the wiki's content language. sidebar/de is the German
     * version of sidebar.
     *
     * ## OPTIONS
     *
     * <key>
     * : Message key, e.g. sidebar or sitenotice, optionally with /<language code>.
     *
     * ## EXAMPLES
     *
     *     mw message get sidebar
     *     mw message get sitenotice > sitenotice.wiki
     *     mw message get sidebar/de
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function get(array $args, array $assocArgs): void
    {
        $key = $this->key($args[0]);
        [$base, , $language] = $this->split($key);
        $text = $this->text($base, $language);
        if ($text === false) {
            Runner::error("Message '$key' doesn't exist.");
        }
        Runner::line($text);
    }

    /**
     * Replaces the text of a message, read from a file or stdin.
     *
     * Saves the page MediaWiki:<Key> as a normal edit; for the wiki's content language, the page
     * without the /<language code>. To go back to MediaWiki's default text, delete that page with
     * `mw page delete`.
     *
     * ## OPTIONS
     *
     * <key>
     * : Message key, e.g. sidebar or sitenotice, optionally with /<language code>.
     *
     * [<file>]
     * : File with the new text. Reads stdin if left out or -.
     *
     * [--summary=<summary>]
     * : Edit summary.
     *
     * ## EXAMPLES
     *
     *     mw message update sitenotice notice.wiki --summary='Maintenance on Friday'
     *     echo '' | mw message update sitenotice
     *     mw page delete MediaWiki:Sitenotice --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function update(array $args, array $assocArgs): void
    {
        $key = $this->key($args[0]);
        [$base, $code, $language] = $this->split($key);
        // MediaWiki reads a code such as 'no' from the page of the code it stands for ('nb').
        if ($code !== $language->getCode()) {
            Runner::error("Use the language code '{$language->getCode()}' instead of '$code'.");
        }
        $contentLanguage = $this->services()->getContentLanguage();
        // MediaWiki reads the content language's version from the page without the suffix.
        $name = $code === $contentLanguage->getCode() ? $base : "$base/$code";
        $title = $this->services()->getTitleFactory()->makeTitleSafe(NS_MEDIAWIKI, $name);
        // A title that differs from the key (a fragment, collapsed underscores) isn't the page
        // MediaWiki reads for this message.
        if ($title === null || $contentLanguage->lcfirst($title->getDBkey()) !== $name) {
            Runner::error("Invalid message key '$key'.");
        }
        $page = $this->services()->getWikiPageFactory()->newFromTitle($title);
        $exists = $page->exists();
        // A new page for a key MediaWiki doesn't know, or with a suffix that isn't a language,
        // would be a message nothing reads.
        if (
            !$exists
            && (str_contains($base, '/')
                || $this->text($base, $language) === false)
        ) {
            Runner::error("Message '$key' doesn't exist.");
        }
        $this->failIfReadOnly();
        $content = $this->newContent($page->getContentModel(), $args[1] ?? '-');
        // After all checks: the performer can be a system user that gets created.
        $performer = $this->performer();
        $summary = (string) ($assocArgs['summary'] ?? '');
        $flags = $exists ? EDIT_UPDATE : EDIT_NEW;
        $revision = $this->saveContent($page, $content, $performer, $summary, $flags);
        if ($revision === null) {
            Runner::warning("No change: message '$key' already has this text.");
            return;
        }
        Runner::success("Updated message '$key' (revision {$revision->getId()}).");
    }

    /**
     * Lists the messages, sorted by key.
     *
     * The messages MediaWiki and its extensions define, and those the wiki has a page for in the
     * MediaWiki namespace, including language versions such as sidebar/de. customized says
     * whether the wiki has its own version. value is the current text.
     *
     * ## OPTIONS
     *
     * [--customized]
     * : Only list messages the wiki has its own version of.
     *
     * [--search=<pattern>]
     * : Only list keys that match the pattern. * matches any characters, e.g. *sidebar*.
     *
     * [--limit=<n>]
     * : List at most this many messages.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: key, customized, value. Default: key, customized.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw message list --customized
     *     mw message list --search='*sidebar*' --format=json --fields=key,value
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        $search = isset($assocArgs['search']) ? (string) $assocArgs['search'] : null;
        $customized = $this->customized();
        $keys = array_keys($customized);
        if (empty($assocArgs['customized'])) {
            $keys = array_unique([...$this->keys(), ...$keys]);
        }
        // PHP turns number-only array keys such as '404' into integers.
        $keys = array_map('strval', $keys);
        sort($keys, SORT_STRING);
        $rows = [];
        foreach ($keys as $key) {
            if ($search !== null && !fnmatch($search, $key, FNM_CASEFOLD)) {
                continue;
            }
            $rows[] = ['key' => $key, 'customized' => isset($customized[$key])];
            if (count($rows) === $limit) {
                break;
            }
        }
        $defaults = ['key', 'customized'];
        // Reading a text is slow, so only when it's shown.
        if (in_array('value', Formatter::fields($assocArgs, $defaults, null), true)) {
            foreach ($rows as &$row) {
                [$base, , $language] = $this->split($row['key']);
                $row['value'] = (string) $this->text($base, $language);
            }
            unset($row);
        }
        Formatter::items($rows, $assocArgs, $defaults);
    }

    /**
     * The message key as MediaWiki reads it: underscores for spaces, a lowercase first letter.
     */
    private function key(string $input): string
    {
        $key = trim($input);
        if ($key === '') {
            Runner::error("Invalid message key '$input'.");
        }
        // Static in 1.43, an instance method since 1.44; calling it on the instance works in both.
        return $this->services()->getMessageCache()->normalizeKey($key);
    }

    /**
     * The text of a message in a language, from the wiki's page or MediaWiki's default, or false.
     */
    private function text(string $base, Language $language): string|false
    {
        // MessageCache::get(): 1.43 deprecates a language code, 1.44 deprecates a Language (with
        // a warning since 1.45), and 1.47 only takes the code.
        $legacy = version_compare(MW_VERSION, '1.44', '<');
        return $this->services()->getMessageCache()
            ->get($base, true, $legacy ? $language : $language->getCode());
    }

    /**
     * The key without a language suffix, the language code as written, and the language, as
     * MediaWiki reads them: sidebar/de is the German version of sidebar, a key without a suffix
     * is in the content language.
     *
     * @return array{string, string, Language}
     */
    private function split(string $key): array
    {
        [$base, $code] = $this->services()->getMessageCache()->figureMessage($key);
        return [$base, $code, $this->services()->getLanguageFactory()->getLanguage($code)];
    }

    /**
     * The keys of all messages MediaWiki and its extensions define.
     *
     * @return string[]
     */
    private function keys(): array
    {
        $code = $this->services()->getContentLanguage()->getCode();
        $keys = $this->services()->getLocalisationCache()->getSubitemList($code, 'messages');
        return is_array($keys) ? $keys : [];
    }

    /**
     * The keys of messages with a page on the wiki, as array keys.
     *
     * @return array<string,true>
     */
    private function customized(): array
    {
        $titles = $this->services()->getConnectionProvider()->getReplicaDatabase()
            ->newSelectQueryBuilder()
            ->select('page_title')
            ->from('page')
            // MediaWiki doesn't read redirects as messages.
            ->where(['page_namespace' => NS_MEDIAWIKI, 'page_is_redirect' => 0])
            ->caller(__METHOD__)
            ->fetchFieldValues();
        $language = $this->services()->getContentLanguage();
        $keys = [];
        foreach ($titles as $title) {
            $key = $language->lcfirst($title);
            // MediaWiki doesn't read a page with the content language's suffix (Sidebar/en), or
            // with a code it reads from another code's page (Sidebar/no for nb).
            // Other slashes (Foo/bar) are part of a custom message's key.
            [$base, $code, $keyLanguage] = $this->split($key);
            $ignored = $code === $language->getCode() || $code !== $keyLanguage->getCode();
            if ($base !== $key && $ignored) {
                continue;
            }
            $keys[$key] = true;
        }
        return $keys;
    }
}
