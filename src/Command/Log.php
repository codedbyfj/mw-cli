<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\MainConfigNames;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\TitleFormatter;
use MwCli\Command;
use MwCli\Formatter;
use MwCli\Runner;
use stdClass;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\SelectQueryBuilder;

/**
 * Lists log entries.
 */
class Log extends Command
{
    /** LogPage::DELETED_ACTION, which is \LogPage in 1.43 and MediaWiki\Logging\LogPage later. */
    private const DELETED_ACTION = 1;

    /**
     * Lists log entries, newest first, as Special:Log does.
     *
     * Without --type it lists all logs, also those that Special:Log hides by default, such as
     * patrol and tag.
     *
     * Parts of an entry that were hidden with revision deletion or suppression are left empty, and
     * the filters don't match them.
     *
     * ## OPTIONS
     *
     * [--type=<type>]
     * : Only entries of this log, e.g. delete, move, block or newusers.
     *
     * [--by=<username>]
     * : Only entries by this user: a name, an ID if no user has that name, or an IP address.
     *
     * [--page=<title>]
     * : Only entries about this page or user page, e.g. 'User:Alice'.
     *
     * [--limit=<n>]
     * : How many entries to list. Default: 50.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: id, timestamp, type, action, title, user, comment.
     * Default: id, timestamp, type, action, title, user.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw log list --limit=10
     *     mw log list --type=delete --by=Admin
     *     mw log list --page='User:Alice' --fields=timestamp,type,action,user,comment
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $dbr = $this->services()->getConnectionProvider()->getReplicaDatabase();
        $query = $dbr->newSelectQueryBuilder()
            ->select([
                'log_id', 'log_timestamp', 'log_type', 'log_action', 'log_namespace', 'log_title',
                'log_deleted', 'actor_name', 'comment_text',
            ])
            ->from('logging')
            ->join('actor', null, 'actor_id = log_actor')
            ->join('comment', null, 'comment_id = log_comment_id')
            ->orderBy(['log_timestamp', 'log_id'], 'DESC')
            ->limit($this->limit($assocArgs) ?? 50)
            ->caller(__METHOD__);
        $this->filter($query, $dbr, $assocArgs);

        $formatter = $this->services()->getTitleFormatter();
        $rows = [];
        foreach ($query->fetchResultSet() as $row) {
            /** @var stdClass $row */
            $rows[] = self::row($row, $formatter);
        }
        Formatter::items($rows, $assocArgs, ['id', 'timestamp', 'type', 'action', 'title', 'user']);
    }

    /**
     * Adds the conditions for --type, --by and --page.
     *
     * @param array<string,string|bool> $assocArgs
     */
    private function filter(
        SelectQueryBuilder $query,
        IReadableDatabase $dbr,
        array $assocArgs
    ): void {

        if (isset($assocArgs['type'])) {
            // '' is the list of all logs on Special:Log.
            $types = array_filter($this->services()->getMainConfig()->get(MainConfigNames::LogTypes));
            sort($types);
            if (!in_array($assocArgs['type'], $types, true)) {
                Runner::error("Unknown log type '{$assocArgs['type']}'. Use one of: "
                    . implode(', ', $types) . '.');
            }
            $query->andWhere(['log_type' => $assocArgs['type']]);
        }
        if (isset($assocArgs['by'])) {
            $name = $this->userName('by', (string) $assocArgs['by']);
            // Don't reveal who made entries whose performer is hidden.
            $query->andWhere([
                'actor_name' => $name,
                $dbr->bitAnd('log_deleted', RevisionRecord::DELETED_USER) . ' = 0',
            ]);
        }
        if (isset($assocArgs['page'])) {
            $page = (string) $assocArgs['page'];
            $title = $this->services()->getTitleFactory()->newFromText($page);
            // Interwiki titles and a bare "#fragment" name no page of this wiki.
            if (!$title || $title->isExternal() || $title->getDBkey() === '') {
                Runner::error("Invalid title '$page'.");
            }
            // Don't reveal entries whose target is hidden.
            $query->andWhere([
                'log_namespace' => $title->getNamespace(),
                'log_title' => $title->getDBkey(),
                $dbr->bitAnd('log_deleted', self::DELETED_ACTION) . ' = 0',
            ]);
        }
    }

    /**
     * @return array<string,mixed>
     */
    private static function row(stdClass $row, TitleFormatter $formatter): array
    {
        $hidden = (int) $row->log_deleted;
        $hideAction = $hidden & self::DELETED_ACTION;
        return [
            'id' => (int) $row->log_id,
            'timestamp' => self::timestamp($row->log_timestamp),
            'type' => $row->log_type,
            // Hidden by revision deletion or suppression.
            'action' => $hideAction ? null : $row->log_action,
            'title' => $hideAction
                ? null
                : $formatter->formatTitle((int) $row->log_namespace, $row->log_title),
            'user' => $hidden & RevisionRecord::DELETED_USER ? null : $row->actor_name,
            'comment' => $hidden & RevisionRecord::DELETED_COMMENT ? null : $row->comment_text,
        ];
    }
}
