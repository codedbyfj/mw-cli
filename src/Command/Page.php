<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\Category\Category;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\Content;
use MediaWiki\Linker\LinksMigration;
use MediaWiki\MainConfigNames;
use MediaWiki\Page\PageIdentity;
use MediaWiki\Page\PageSelectQueryBuilder;
use MediaWiki\Page\UndeletePage;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MwCli\Command;
use MwCli\Formatter;
use MwCli\Runner;
use StatusValue;
use stdClass;
use Wikimedia\ParamValidator\TypeDef\ExpiryDef;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\IReadableDatabase;

/**
 * Reads, edits, lists, deletes, moves, protects and purges pages, shows their history and
 * revisions, and lists their links and categories.
 */
class Page extends Command
{
    public const GROUPS = [
        'category' => 'Lists the categories of a page.',
        'revision' => 'Prints a revision of a page, or the diff between two.',
    ];

    /** Link types of `page links` and their tables. */
    private const LINK_TYPES = [
        'link' => 'pagelinks',
        'template' => 'templatelinks',
        'file' => 'imagelinks',
        'category' => 'categorylinks',
    ];

    /**
     * Old columns ("from", title) and namespace of link tables that LinksMigration doesn't know in
     * 1.43 and may still read in 1.44 and 1.45.
     */
    private const OLD_LINK_TABLES = [
        'imagelinks' => ['il_from', 'il_to', NS_FILE],
        'categorylinks' => ['cl_from', 'cl_to', NS_CATEGORY],
    ];

    /**
     * Prints the wikitext of a page.
     *
     * ## OPTIONS
     *
     * <title>
     * : Page title.
     *
     * ## EXAMPLES
     *
     *     mw page get Main_Page
     *     mw page get 'Help:Contents' > contents.wiki
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function get(array $args, array $assocArgs): void
    {
        $title = $this->title($args[0]);
        $revision = $this->services()->getRevisionLookup()->getRevisionByTitle($title);
        Runner::line($this->revisionText($revision ?? $this->missing($title)));
    }

    /**
     * Lists the revisions of a page, newest first.
     *
     * Parts of a revision that were hidden with revision deletion or suppression are left empty.
     *
     * ## OPTIONS
     *
     * <title>
     * : Page title.
     *
     * [--limit=<n>]
     * : How many revisions to list. Default: 50.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: id, timestamp, user, size, minor, comment, parent.
     * Default: id, timestamp, user, size, comment.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw page history Main_Page --limit=10
     *     mw page history Sandbox --fields=id,timestamp,user,minor --format=json
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function history(array $args, array $assocArgs): void
    {
        $title = $this->existing($args)[0];
        $dbr = $this->services()->getConnectionProvider()->getReplicaDatabase();
        $result = $this->services()->getRevisionStore()->newSelectQueryBuilder($dbr)
            ->joinComment()
            ->where(['rev_page' => $title->getArticleID()])
            ->orderBy(['rev_timestamp', 'rev_id'], 'DESC')
            ->limit($this->limit($assocArgs) ?? 50)
            ->caller(__METHOD__)
            ->fetchResultSet();
        $rows = [];
        foreach ($result as $row) {
            /** @var stdClass $row */
            $hidden = (int) $row->rev_deleted;
            $rows[] = [
                'id' => (int) $row->rev_id,
                'timestamp' => self::timestamp($row->rev_timestamp),
                'user' => $hidden & RevisionRecord::DELETED_USER ? null : $row->rev_user_text,
                'size' => (int) $row->rev_len,
                'minor' => (bool) $row->rev_minor_edit,
                'comment' => $hidden & RevisionRecord::DELETED_COMMENT
                    ? null
                    : $row->rev_comment_text,
                'parent' => (int) $row->rev_parent_id ?: null,
            ];
        }
        Formatter::items($rows, $assocArgs, ['id', 'timestamp', 'user', 'size', 'comment']);
    }

    /**
     * Creates a page with text read from a file or stdin.
     *
     * ## OPTIONS
     *
     * <title>
     * : Page title.
     *
     * [<file>]
     * : File with the text. Reads stdin if left out or -.
     *
     * [--summary=<summary>]
     * : Edit summary. If left out, MediaWiki fills one in.
     *
     * [--porcelain]
     * : Print only the page ID, for scripts.
     *
     * ## EXAMPLES
     *
     *     mw page create Sandbox sandbox.wiki --summary='New sandbox'
     *     echo 'Hello' | mw --user=Admin page create Sandbox
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function create(array $args, array $assocArgs): void
    {
        $title = $this->title($args[0]);
        $page = $this->services()->getWikiPageFactory()->newFromTitle($title);
        $name = $title->getPrefixedText();
        if ($page->exists()) {
            Runner::error("Page '$name' already exists.");
        }
        $performer = $this->performer();
        $content = $this->content($page->getContentModel(), $args[1] ?? '-');
        $summary = (string) ($assocArgs['summary'] ?? '');
        /** @var RevisionRecord $revision A new page always gets a revision. */
        $revision = $this->save($page, $content, $performer, $summary, EDIT_NEW);
        if (!empty($assocArgs['porcelain'])) {
            Runner::line((string) $revision->getPageId());
            return;
        }
        Runner::success("Created page '$name' (revision {$revision->getId()}).");
    }

    /**
     * Replaces the text of a page, read from a file or stdin.
     *
     * ## OPTIONS
     *
     * <title>
     * : Page title.
     *
     * [<file>]
     * : File with the new text. Reads stdin if left out or -.
     *
     * [--summary=<summary>]
     * : Edit summary. If left out, MediaWiki fills one in for blanked or replaced pages.
     *
     * [--minor]
     * : Mark the edit as minor.
     *
     * ## EXAMPLES
     *
     *     mw page update Sandbox sandbox.wiki --summary='Reset sandbox'
     *     echo 'Hello' | mw --user=Admin page update Sandbox --minor
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function update(array $args, array $assocArgs): void
    {
        $title = $this->title($args[0]);
        $page = $this->services()->getWikiPageFactory()->newFromTitle($title);
        if (!$page->exists()) {
            $this->missing($title);
        }
        $performer = $this->performer();
        $content = $this->content($page->getContentModel(), $args[1] ?? '-');
        $name = $title->getPrefixedText();
        $summary = (string) ($assocArgs['summary'] ?? '');
        $flags = EDIT_UPDATE | (!empty($assocArgs['minor']) ? EDIT_MINOR : 0);
        $revision = $this->save($page, $content, $performer, $summary, $flags);
        if ($revision === null) {
            Runner::warning("No change: page '$name' already has this text.");
            return;
        }
        Runner::success("Updated page '$name' (revision {$revision->getId()}).");
    }

    /**
     * Restores deleted pages with all their deleted revisions.
     *
     * A page that was recreated since gets the old revisions back in its history. Revisions hidden
     * with revision deletion stay hidden, but MediaWiki refuses to restore a page whose new current
     * revision would have hidden text, as on Special:Undelete. File pages get their deleted file
     * versions back, too. Old file versions deleted on their own aren't found.
     *
     * ## OPTIONS
     *
     * <title>...
     * : Page titles.
     *
     * [--reason=<reason>]
     * : Reason for the deletion log.
     *
     * [--yes]
     * : Don't ask for confirmation.
     *
     * ## EXAMPLES
     *
     *     mw page undelete Sandbox --reason='Deleted by mistake' --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function undelete(array $args, array $assocArgs): void
    {
        $archive = $this->services()->getArchivedRevisionLookup();
        $titles = $this->titlesWhere(
            $args,
            static fn (Title $title): bool => $archive->hasArchivedRevisions($title),
            'has no deleted revisions',
            'have no deleted revisions'
        );
        $question = count($titles) === 1
            ? "Restore '{$titles[0]->getPrefixedText()}'?"
            : 'Restore ' . count($titles) . ' pages?';
        // MediaWiki throws instead of returning a status when the wiki is read-only.
        $this->failIfReadOnly();
        $performer = $this->performer();
        Runner::confirm($question, $assocArgs);
        $factory = $this->services()->getUndeletePageFactory();
        foreach ($titles as $title) {
            $undelete = $factory->newUndeletePage($title->toPageIdentity(), $performer);
            $status = $undelete->undeleteUnsafe((string) ($assocArgs['reason'] ?? ''));
            $this->check($status);
            // One line: no test makes MediaWiki warn here.
            $status->isGood() || Runner::warning($this->statusText($status));
            // No value if a hook stopped the restore with a warning.
            $count = (int) ($status->getValue()[UndeletePage::REVISIONS_RESTORED] ?? 0);
            $name = $title->getPrefixedText();
            $count > 0 || Runner::error("Page '$name' wasn't restored.");
            Runner::success("Restored page '$name' (" . self::plural($count, 'revision') . ').');
        }
    }

    /**
     * Lists pages.
     *
     * Pages are sorted by namespace, then title, unless --orderby says otherwise. Subcategories and
     * files in a category are pages in the Category (14) and File (6) namespaces, so --namespace
     * picks them out.
     *
     * ## OPTIONS
     *
     * [--namespace=<namespace>]
     * : Namespace number or name. All namespaces if left out.
     *
     * [--prefix=<prefix>]
     * : Only titles that start with this, without the namespace.
     *
     * [--category=<category>]
     * : Only pages in this category, e.g. Fruit or Category:Fruit. The prefix can be in the
     * wiki's language.
     *
     * [--author=<username>]
     * : Only pages this user created, that is, whose earliest revision is theirs: a name, an ID
     * if no user has that name, or an IP address. Pages whose first revision hides the user don't
     * count.
     *
     * [--redirect]
     * : Only redirects. --no-redirect lists only pages that aren't redirects.
     *
     * [--min-size=<bytes>]
     * : Only pages at least this long.
     *
     * [--max-size=<bytes>]
     * : Only pages at most this long.
     *
     * [--orderby=<field>]
     * : Sort by title (namespace, then title), id, length or touched. Default: title.
     *
     * [--order=<order>]
     * : asc or desc. Default: asc.
     *
     * [--limit=<n>]
     * : List at most this many pages.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: id, title, namespace, redirect, length (in bytes), touched
     * (last change, including cache updates), latest (revision ID) and model (content model).
     * Default: id, title.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw page list --namespace=Help
     *     mw page list --prefix=Sandbox/ --format=ids
     *     mw page list --category=Fruit --namespace=Category --field=title
     *     mw page list --author=Spammer --namespace=0 --field=title
     *     mw page list --no-redirect --orderby=length --order=desc --limit=10 --fields=title,length
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $db = $this->services()->getConnectionProvider()->getReplicaDatabase();
        $store = $this->services()->getPageStore();
        // Only fetchPageRecords() selects the columns itself.
        $query = $store->newSelectQueryBuilder($db)->select($store->getSelectFields())
            ->caller(__METHOD__);
        $this->applyLimit($query, $assocArgs);
        $query->orderBy(...self::pageOrder($assocArgs));
        $this->filterPages($query, $db, $assocArgs);

        $titles = $this->services()->getTitleFactory();
        $rows = [];
        foreach ($query->fetchResultSet() as $row) {
            /** @var stdClass $row */
            $title = $titles->makeTitle((int) $row->page_namespace, $row->page_title);
            $rows[] = [
                'id' => (int) $row->page_id,
                'title' => $title->getPrefixedText(),
                'namespace' => (int) $row->page_namespace,
                'redirect' => (bool) $row->page_is_redirect,
                'length' => (int) $row->page_len,
                'touched' => self::timestamp($row->page_touched),
                'latest' => (int) $row->page_latest,
                // Pages from before content models were stored use their title's default.
                'model' => $row->page_content_model ?? $title->getContentModel(),
            ];
        }
        Formatter::items($rows, $assocArgs, ['id', 'title']);
    }

    /**
     * Adds the conditions of `page list`.
     *
     * @param array<string,string|bool> $assocArgs
     */
    private function filterPages(
        PageSelectQueryBuilder $query,
        IReadableDatabase $db,
        array $assocArgs
    ): void {

        $namespace = isset($assocArgs['namespace'])
            ? $this->namespace((string) $assocArgs['namespace'])
            : null;
        if ($namespace !== null) {
            $query->whereNamespace($namespace);
        }
        if (isset($assocArgs['prefix'])) {
            $prefix = (string) $assocArgs['prefix'];
            $query->where($this->titlePrefix($db, 'page_title', $prefix, $namespace ?? NS_MAIN));
        }
        if (isset($assocArgs['category'])) {
            // No page has ID 0, and an empty list would be invalid SQL.
            $query->where(['page_id' => $this->memberIds((string) $assocArgs['category']) ?: [0]]);
        }
        if (isset($assocArgs['author'])) {
            $query->where($this->createdBy($db, (string) $assocArgs['author']));
        }
        if (isset($assocArgs['redirect'])) {
            $query->where(['page_is_redirect' => $assocArgs['redirect'] ? 1 : 0]);
        }
        // Strings, as PHPStan misreads the operators expr() accepts; bytes() returns an int.
        if (isset($assocArgs['min-size'])) {
            $query->where('page_len >= ' . self::bytes($assocArgs, 'min-size'));
        }
        if (isset($assocArgs['max-size'])) {
            $query->where('page_len <= ' . self::bytes($assocArgs, 'max-size'));
        }
    }

    /**
     * The IDs of a category's members. getMembers() hides the categorylinks schema change after
     * 1.43. It only collects the IDs, so the page query still sorts, filters and limits.
     *
     * @return int[]
     */
    private function memberIds(string $category): array
    {
        $ids = [];
        foreach (Category::newFromTitle($this->category($category))->getMembers() as $member) {
            $ids[] = $member->getArticleID();
        }
        return $ids;
    }

    /**
     * @param array<string,string|bool> $assocArgs
     */
    private static function bytes(array $assocArgs, string $option): int
    {
        $bytes = (string) $assocArgs[$option];
        if (!ctype_digit($bytes)) {
            Runner::error("--$option must be a number of bytes.");
        }
        return (int) $bytes;
    }

    /**
     * The ORDER BY of `page list`: columns and direction.
     *
     * @param array<string,string|bool> $assocArgs
     * @return array{string[], string}
     */
    private static function pageOrder(array $assocArgs): array
    {
        $columns = [
            'title' => ['page_namespace', 'page_title'],
            'id' => ['page_id'],
            // The ID breaks ties, so the order is the same on every run.
            'length' => ['page_len', 'page_id'],
            'touched' => ['page_touched', 'page_id'],
        ];
        $orderBy = (string) ($assocArgs['orderby'] ?? 'title');
        $order = (string) ($assocArgs['order'] ?? 'asc');
        if (!isset($columns[$orderBy])) {
            Runner::error("Invalid orderby '$orderBy'. Use one of: "
                . implode(', ', array_keys($columns)) . '.');
        }
        if (!in_array($order, ['asc', 'desc'], true)) {
            Runner::error("Invalid order '$order'. Use one of: asc, desc.");
        }
        return [$columns[$orderBy], strtoupper($order)];
    }

    /**
     * Lists the categories of a page.
     *
     * Categories are sorted by name. Hidden categories are included.
     *
     * ## OPTIONS
     *
     * <title>
     * : Page title.
     *
     * [--limit=<n>]
     * : List at most this many categories.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: title (the category's title, as in `mw category list`).
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw page category list Main_Page
     *     mw page category list Apple --field=title
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function categoryList(array $args, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        $title = $this->title($args[0]);
        if (!$title->exists()) {
            $this->missing($title);
        }
        $categories = [];
        foreach ($this->services()->getWikiPageFactory()->newFromTitle($title)->getCategories() as $category) {
            $categories[] = $category->getText();
        }
        sort($categories);
        $rows = [];
        // getCategories() takes no limit, and a page has few categories.
        foreach (array_slice($categories, 0, $limit) as $category) {
            $rows[] = ['title' => $category];
        }
        Formatter::items($rows, $assocArgs, ['title']);
    }

    /**
     * Lists the pages a page links to, the pages it transcludes, the files it uses and its
     * categories.
     *
     * Reads MediaWiki's link tables. After a template changes, they can lag behind until the job
     * queue has run.
     *
     * ## OPTIONS
     *
     * <title>
     * : Page title.
     *
     * [--type=<type>]
     * : Only list links of this type: link, template (a transcluded page), file (a file the page
     * uses) or category.
     *
     * [--limit=<n>]
     * : List at most this many links.
     *
     * [--format=<format>]
     * : table, json, csv, yaml or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: type, title, namespace. Default: type, title.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw page links Main_Page
     *     mw page links Main_Page --type=template --field=title
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function links(array $args, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        $types = self::LINK_TYPES;
        if (isset($assocArgs['type'])) {
            $type = (string) $assocArgs['type'];
            self::known([$type], array_keys($types), 'type');
            $types = [$type => $types[$type]];
        }
        $title = $this->existing($args)[0];

        $db = $this->linksDatabase();
        $formatter = $this->services()->getTitleFormatter();
        $rows = [];
        foreach ($types as $type => $table) {
            $remaining = $limit === null ? null : $limit - count($rows);
            if ($remaining === 0) {
                break;
            }
            [$from, $info, $nsField, $titleField] = $this->linkQuery($table);
            $query = $db->newSelectQueryBuilder()->queryInfo($info)
                ->where([$from => $title->getId()])
                ->orderBy([$nsField, $titleField])
                ->caller(__METHOD__);
            if ($remaining !== null) {
                $query->limit($remaining);
            }
            foreach ($query->fetchResultSet() as $row) {
                /** @var stdClass $row */
                $namespace = (int) $row->$nsField;
                $rows[] = [
                    'type' => $type,
                    'title' => $formatter->formatTitle($namespace, $row->$titleField),
                    'namespace' => $namespace,
                ];
            }
        }
        Formatter::items($rows, $assocArgs, ['type', 'title']);
    }

    /**
     * The "from" column, query info, namespace and title fields to read a link table.
     *
     * @return array{string, array<string,mixed>, string, string}
     */
    private function linkQuery(string $table): array
    {
        $migration = $this->services()->getLinksMigration();
        $old = self::OLD_LINK_TABLES[$table] ?? null;
        $fields = isset(LinksMigration::$mapping[$table]) ? $migration->getTitleFields($table) : [];
        // In 1.44 and 1.45, imagelinks and categorylinks can still read their old columns, and
        // LinksMigration gives their namespace as a number instead of a field.
        if ($old === null || is_string($fields[0] ?? null)) {
            [$nsField, $titleField] = $fields;
            $from = LinksMigration::$mapping[$table]['page_id'];
            return [$from, $migration->getQueryInfo($table), $nsField, $titleField];
        }
        [$from, $column, $namespace] = $old;
        $fields = ['link_namespace' => (string) $namespace, 'link_title' => $column];
        $info = ['tables' => [$table], 'fields' => $fields, 'joins' => []];
        return [$from, $info, 'link_namespace', 'link_title'];
    }

    /**
     * Prints the wikitext of a revision.
     *
     * ## OPTIONS
     *
     * <id>
     * : Revision ID, as in `mw page history`.
     *
     * ## EXAMPLES
     *
     *     mw page revision get 42
     *     mw page revision get 42 > old.wiki
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function revisionGet(array $args, array $assocArgs): void
    {
        Runner::line($this->revisionText($this->revision($args[0])));
    }

    /**
     * Prints a unified diff between two revisions.
     *
     * ## OPTIONS
     *
     * <from>
     * : Revision ID.
     *
     * [<to>]
     * : Revision ID to compare with, of any page. Default: the current revision of the page.
     *
     * ## EXAMPLES
     *
     *     mw page revision diff 40
     *     mw page revision diff 40 42
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function revisionDiff(array $args, array $assocArgs): void
    {
        $from = $this->revision($args[0]);
        $to = isset($args[1])
            ? $this->revision($args[1])
            // From the primary database, so a lagging replica can't hide newer revisions.
            : $this->services()->getRevisionLookup()
                ->getRevisionByTitle($from->getPage(), 0, IDBAccessObject::READ_LATEST) ?? $from;
        $old = $this->revisionText($from);
        $new = $this->revisionText($to);
        if ($old === $new) {
            Runner::success("Revisions {$from->getId()} and {$to->getId()} have the same text.");
            return;
        }
        Runner::line(self::diff($this->revisionName($from), $old, $this->revisionName($to), $new));
    }

    /**
     * The revision with this ID, or fails.
     */
    private function revision(string $id): RevisionRecord
    {
        if (!ctype_digit($id) || (int) $id < 1) {
            Runner::error("Invalid revision ID '$id'.");
        }
        return $this->services()->getRevisionLookup()->getRevisionById((int) $id)
            ?? Runner::error("Revision $id doesn't exist.");
    }

    /**
     * The main slot's text, or fails if it was hidden with revision deletion or suppression.
     */
    private function revisionText(RevisionRecord $revision): string
    {
        $content = $revision->getContent(SlotRecord::MAIN)
            ?? Runner::error("The text of revision {$revision->getId()} is hidden.");
        return $content->serialize();
    }

    /**
     * "Title (timestamp) - ID n" for a diff header.
     */
    private function revisionName(RevisionRecord $revision): string
    {
        return sprintf(
            '%s (%s) - ID %d',
            $this->services()->getTitleFormatter()->getPrefixedText($revision->getPage()),
            self::timestamp($revision->getTimestamp()),
            $revision->getId()
        );
    }

    /**
     * Deletes pages.
     *
     * ## OPTIONS
     *
     * <title>...
     * : Page titles.
     *
     * [--reason=<reason>]
     * : Reason for the deletion log.
     *
     * [--yes]
     * : Don't ask for confirmation.
     *
     * ## EXAMPLES
     *
     *     mw page delete Sandbox 'Old page' --reason=Cleanup --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function delete(array $args, array $assocArgs): void
    {
        $titles = $this->existing($args);
        $question = count($titles) === 1
            ? "Delete '{$titles[0]->getPrefixedText()}'?"
            : 'Delete ' . count($titles) . ' pages?';
        Runner::confirm($question, $assocArgs);
        $performer = $this->performer();
        $factory = $this->services()->getDeletePageFactory();
        foreach ($titles as $title) {
            $delete = $factory->newDeletePage($title->toPageIdentity(), $performer);
            $this->check($delete->deleteUnsafe((string) ($assocArgs['reason'] ?? '')));
            Runner::success("Deleted page '{$title->getPrefixedText()}'.");
        }
    }

    /**
     * Moves (renames) a page.
     *
     * Only this page moves. Its talk page and subpages stay where they are.
     *
     * ## OPTIONS
     *
     * <from>
     * : Current title.
     *
     * <to>
     * : New title.
     *
     * [--reason=<reason>]
     * : Reason for the move log.
     *
     * [--no-redirect]
     * : Don't leave a redirect at the old title.
     *
     * ## EXAMPLES
     *
     *     mw page move Sandbox 'Help:Sandbox' --reason='Belongs in Help' --no-redirect
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function move(array $args, array $assocArgs): void
    {
        $from = $this->title($args[0]);
        $to = $this->title($args[1]);
        $move = $this->services()->getMovePageFactory()->newMovePage($from, $to);
        $this->check($move->isValidMove());
        $this->check($move->move(
            $this->performer(),
            (string) ($assocArgs['reason'] ?? ''),
            ($assocArgs['redirect'] ?? true) !== false
        ));
        Runner::success("Moved page '{$from->getPrefixedText()}' to '{$to->getPrefixedText()}'.");
    }

    /**
     * Changes who may edit or move a page.
     *
     * Levels come from $wgRestrictionLevels, e.g. autoconfirmed or sysop. Use `all` to lift a
     * restriction. Restrictions you don't pass stay as they are.
     *
     * ## OPTIONS
     *
     * <title>
     * : Page title.
     *
     * [--edit=<level>]
     * : Who may edit.
     *
     * [--move=<level>]
     * : Who may move.
     *
     * [--expiry=<expiry>]
     * : When the new restrictions end, e.g. "1 week" or a date. Default: infinite.
     *
     * [--reason=<reason>]
     * : Reason for the protection log.
     *
     * ## EXAMPLES
     *
     *     mw page protect Main_Page --edit=sysop --move=sysop --reason='High traffic'
     *     mw page protect Sandbox --edit=autoconfirmed --expiry='2 weeks'
     *     mw page protect Sandbox --edit=all
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function protect(array $args, array $assocArgs): void
    {
        $title = $this->existing([$args[0]])[0];
        if (!isset($assocArgs['edit']) && !isset($assocArgs['move'])) {
            Runner::error('Pass --edit or --move.');
        }
        $input = (string) ($assocArgs['expiry'] ?? 'infinity');
        $expiry = in_array($input, ExpiryDef::INFINITY_VALS, true) ? 'infinity' : strtotime($input);
        if ($expiry === false || ($expiry !== 'infinity' && $expiry <= time())) {
            Runner::error(
                "Invalid expiry '$input'. Use a future time like '1 week' or 'infinite'."
            );
        }

        [$limit, $expiries] = $this->restrictions($title, $assocArgs, $expiry);
        $cascade = $this->services()->getRestrictionStore()->areRestrictionsCascading($title);
        $page = $this->services()->getWikiPageFactory()->newFromTitle($title);
        $this->check($page->doUpdateRestrictions(
            $limit,
            $expiries,
            $cascade,
            (string) ($assocArgs['reason'] ?? ''),
            $this->performer()
        ));
        $now = array_map(
            static fn (string $action, string $level): string => "$action=" . ($level ?: 'all'),
            array_keys($limit),
            $limit
        );
        $name = $title->getPrefixedText();
        Runner::success("Protected page '$name': " . implode(', ', $now) . '.');
    }

    /**
     * The levels and expiries for doUpdateRestrictions(). It replaces all restrictions, so the
     * ones without an option are passed on unchanged.
     *
     * @param array<string,string|bool> $assocArgs
     * @return array{0: array<string,string>, 1: array<string,string|int|null>}
     */
    private function restrictions(Title $title, array $assocArgs, string|int $expiry): array
    {
        $config = $this->services()->getMainConfig();
        $levels = array_diff($config->get(MainConfigNames::RestrictionLevels), ['']);
        $store = $this->services()->getRestrictionStore();
        $limit = [];
        $expiries = [];
        foreach ($store->listApplicableRestrictionTypes($title) as $action) {
            $level = $assocArgs[$action] ?? null;
            if ($level === null) {
                $limit[$action] = implode(',', $store->getRestrictions($title, $action));
                $expiries[$action] = $store->getRestrictionExpiry($title, $action);
                continue;
            }
            if (!is_string($level) || ($level !== 'all' && !in_array($level, $levels, true))) {
                $allowed = implode(', ', $levels);
                Runner::error("Invalid --$action level '$level'. Use all, $allowed.");
            }
            $limit[$action] = $level === 'all' ? '' : $level;
            $expiries[$action] = $expiry;
        }
        return [$limit, $expiries];
    }

    /**
     * Clears the parser and page caches of pages.
     *
     * ## OPTIONS
     *
     * <title>...
     * : Page titles.
     *
     * ## EXAMPLES
     *
     *     mw page purge Main_Page 'Help:Contents'
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function purge(array $args, array $assocArgs): void
    {
        foreach ($this->existing($args) as $title) {
            $name = $title->getPrefixedText();
            $purged = $this->services()->getWikiPageFactory()->newFromTitle($title)->doPurge();
            $stopped = "A hook stopped purging page '$name'.";
            $purged ? Runner::success("Purged page '$name'.") : Runner::warning($stopped);
        }
    }

    private function title(string $name): Title
    {
        $title = $this->services()->getTitleFactory()->newFromText($name);
        if ($title === null || !$title->canExist()) {
            Runner::error("Invalid title '$name'.");
        }
        return $title;
    }

    /**
     * Titles for these names, duplicates removed. Fails before anything changes if a page
     * doesn't exist.
     *
     * @param string[] $names
     * @return list<Title>
     */
    private function existing(array $names): array
    {
        return $this->titlesWhere(
            $names,
            static fn (Title $title): bool => $title->exists(),
            "doesn't exist",
            "don't exist"
        );
    }

    /**
     * The titles, without repeats, if the check holds for all of them, or fails naming the others:
     * "Page 'X' $one." or "Pages 'X', 'Y' $many."
     *
     * @param string[] $names
     * @param callable(Title): bool $check
     * @return list<Title>
     */
    private function titlesWhere(array $names, callable $check, string $one, string $many): array
    {
        $titles = [];
        foreach ($names as $name) {
            $title = $this->title($name);
            $titles[$title->getPrefixedText()] = $title;
        }
        $failed = array_keys(array_filter($titles, static fn (Title $title): bool => !$check($title)));
        if ($failed) {
            $list = self::quoted($failed);
            Runner::error(count($failed) === 1 ? "Page $list $one." : "Pages $list $many.");
        }
        return array_values($titles);
    }

    private function missing(Title $title): never
    {
        Runner::error("Page '{$title->getPrefixedText()}' doesn't exist.");
    }

    /**
     * Fails with MediaWiki's message if the status isn't OK.
     *
     * A template, not StatusValue<mixed>: StatusValue only became generic after 1.43.
     *
     * @template T of StatusValue
     * @param T $status
     */
    private function check(StatusValue $status): void
    {
        if (!$status->isOK()) {
            Runner::error($this->statusText($status));
        }
    }

    /**
     * New content in this content model, from a file or, for -, stdin.
     */
    private function content(string $model, string $file): Content
    {
        if ($file === '-' && stream_isatty(STDIN)) {
            Runner::error('The text is read from stdin. Pipe it in, or name a file.');
        }
        $text = $file === '-'
            ? stream_get_contents(STDIN)
            // Reading a directory gives '' on Linux, which would blank the page.
            : (is_dir($file) ? false : @file_get_contents($file));
        if ($text === false) {
            Runner::error("Can't read '$file'.");
        }
        return $this->services()->getContentHandlerFactory()
            ->getContentHandler($model)
            ->unserializeContent($text);
    }

    /**
     * Saves the content, or returns null if the text didn't change.
     */
    private function save(
        PageIdentity $page,
        Content $content,
        User $performer,
        string $summary,
        int $flags
    ): ?RevisionRecord {

        $updater = $this->services()->getPageUpdaterFactory()->newPageUpdater($page, $performer);
        $updater->setContent(SlotRecord::MAIN, $content);
        $revision = $updater->saveRevision(
            CommentStoreComment::newUnsavedComment($summary),
            EDIT_AUTOSUMMARY | $flags
        );
        $this->check($updater->getStatus());
        return $revision;
    }

    /**
     * A condition for pages whose first revision, the earliest one, is by this user, unless the
     * revision hides the user. rev_parent_id doesn't tell: it can be NULL on old wikis, and imports
     * or history merges can leave several revisions without a parent. It starts from the user's
     * revisions, so it doesn't look at every page.
     */
    private function createdBy(IReadableDatabase $db, string $author): string
    {
        $first = $db->newSelectQueryBuilder()
            ->select('first.rev_id')
            ->from('revision', 'first')
            ->where('first.rev_page = created.rev_page')
            ->orderBy(['first.rev_timestamp', 'first.rev_id'])
            ->limit(1)
            ->caller(__METHOD__);
        $created = $db->newSelectQueryBuilder()
            // Aliased, as a table prefix would change the bare table name.
            ->select('created.rev_page')
            ->from('revision', 'created')
            ->join('actor', null, 'actor_id = created.rev_actor')
            ->where([
                'actor_name' => $this->userName('author', $author),
                $db->bitAnd('created.rev_deleted', RevisionRecord::DELETED_USER) . ' = 0',
                'created.rev_id = (' . $first->getSQL() . ')',
            ])
            ->caller(__METHOD__);
        return 'page_id IN (' . $created->getSQL() . ')';
    }
}
