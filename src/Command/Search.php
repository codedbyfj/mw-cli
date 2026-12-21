<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;
use MwCli\Runner;

/**
 * Manages the CirrusSearch index.
 */
class Search extends Command
{
    /**
     * Sends the pages to the CirrusSearch index again.
     *
     * Runs CirrusSearch's ForceSearchIndex.php on an index that exists; `mw maint
     * CirrusSearch:UpdateSearchIndexConfig` creates it. Unless both --from-id and --to-id are
     * given, it asks first, because the range is open. For the script's other options, run
     * `mw maint CirrusSearch:ForceSearchIndex`.
     *
     * ## OPTIONS
     *
     * [--from-id=<id>]
     * : Start at this page ID.
     *
     * [--to-id=<id>]
     * : Stop at this page ID.
     *
     * [--queue]
     * : Queue indexing jobs instead of updating the index immediately.
     *
     * [--yes]
     * : Reindex without asking.
     *
     * ## EXAMPLES
     *
     *     mw search index --yes
     *     mw search index --from-id=1 --to-id=100
     *     mw search index --queue --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function index(array $args, array $assocArgs): void
    {
        if (!$this->services()->getExtensionRegistry()->isLoaded('CirrusSearch')) {
            Runner::error('mw search index needs the CirrusSearch extension.');
        }

        $from = self::positiveInt($assocArgs, 'from-id');
        $to = self::positiveInt($assocArgs, 'to-id');
        if ($from !== null && $to !== null && $from > $to) {
            Runner::error('--from-id cannot be greater than --to-id.');
        }
        $queue = !empty($assocArgs['queue']);
        // Without --queue, the script writes only to the search index. Its jobs go to the job
        // queue, which is a database table by default.
        $queue && $this->failIfReadOnly();
        // A range with an open end can cover most of the wiki, so it asks like the whole wiki does.
        $range = match (true) {
            $from === null && $to === null => 'every page',
            $to === null => "every page from ID $from on",
            $from === null => "every page up to ID $to",
            default => null,
        };
        $range === null || Runner::confirm("Reindex $range?", $assocArgs);

        $flags = [];
        $from === null || $flags[] = "--fromId=$from";
        $to === null || $flags[] = "--toId=$to";
        $queue && $flags[] = '--queue';

        $this->maintenance(['CirrusSearch:ForceSearchIndex', ...$flags]);
        Runner::success($queue ? 'Queued jobs that reindex the pages.' : 'Reindexed the pages.');
    }

    /**
     * @param array<string,string|bool> $assocArgs
     */
    private static function positiveInt(array $assocArgs, string $name): ?int
    {
        if (!isset($assocArgs[$name])) {
            return null;
        }
        $value = (string) $assocArgs[$name];
        if (!ctype_digit($value) || (int) $value < 1) {
            Runner::error("--$name must be a positive number.");
        }
        return (int) $value;
    }
}
