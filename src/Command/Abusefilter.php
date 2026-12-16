<?php

declare(strict_types=1);

namespace MwCli\Command;

use Generator;
use MwCli\Command;
use MwCli\Formatter;
use MwCli\Runner;
use stdClass;

/**
 * Lists AbuseFilter filters.
 */
class Abusefilter extends Command
{
    private const STATUSES = ['enabled', 'disabled', 'deleted'];

    /**
     * Lists the AbuseFilter filters, sorted by ID.
     *
     * ## OPTIONS
     *
     * [--status=<status>]
     * : Only filters with this status: enabled, disabled or deleted.
     *
     * [--limit=<n>]
     * : List at most this many filters.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: id, description, status, hits, actions, group, hidden.
     * Default: id, description, status, hits.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw abusefilter list
     *     mw abusefilter list --status=enabled --limit=10
     *     mw abusefilter list --format=json --fields=id,description,hits
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        if (!$this->services()->getExtensionRegistry()->isLoaded('Abuse Filter')) {
            Runner::error('mw abusefilter needs the AbuseFilter extension.');
        }

        $db = $this->services()->getConnectionProvider()->getReplicaDatabase();
        $query = $db->newSelectQueryBuilder()
            ->select([
                'af_id', 'af_public_comments', 'af_enabled', 'af_deleted',
                'af_hit_count', 'af_actions', 'af_group', 'af_hidden',
            ])
            ->from('abuse_filter')
            ->orderBy('af_id')
            ->caller(__METHOD__);

        if (isset($assocArgs['status'])) {
            $status = (string) $assocArgs['status'];
            $where = match ($status) {
                'enabled' => ['af_enabled' => 1, 'af_deleted' => 0],
                'disabled' => ['af_enabled' => 0, 'af_deleted' => 0],
                'deleted' => ['af_deleted' => 1],
                default => Runner::error(
                    "Unknown status '$status'. Use one of: " . implode(', ', self::STATUSES) . '.'
                ),
            };
            $query->where($where);
        }
        $this->applyLimit($query, $assocArgs);

        $result = $query->fetchResultSet();
        $rows = $result->numRows() === 0 ? [] : (static function () use ($result): Generator {
            foreach ($result as $row) {
                /** @var stdClass $row */
                yield [
                    'id' => (int) $row->af_id,
                    'description' => (string) $row->af_public_comments,
                    'status' => match (true) {
                        (bool) $row->af_deleted => 'deleted',
                        (bool) $row->af_enabled => 'enabled',
                        default => 'disabled',
                    },
                    'hits' => (int) $row->af_hit_count,
                    'actions' => (string) $row->af_actions,
                    'group' => (string) $row->af_group,
                    'hidden' => ((int) $row->af_hidden & 1) !== 0,
                ];
            }
        })();

        Formatter::items($rows, $assocArgs, ['id', 'description', 'status', 'hits']);
    }
}
