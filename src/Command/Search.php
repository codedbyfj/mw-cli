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
     * Rebuilds the CirrusSearch index.
     *
     * Runs CirrusSearch's ForceSearchIndex.php. Without --from-id or --to-id it reindexes every
     * page, after asking. For its other options, run `mw maint CirrusSearch:ForceSearchIndex`.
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
     * : Reindex every page without asking.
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
        if ($from === null && $to === null) {
            Runner::confirm('Reindex every page?', $assocArgs);
        }

        $flags = [];
        $from === null || $flags[] = "--fromId=$from";
        $to === null || $flags[] = "--toId=$to";
        empty($assocArgs['queue']) || $flags[] = '--queue';

        $this->maintenance(['CirrusSearch:ForceSearchIndex', ...$flags]);
        $message = empty($assocArgs['queue'])
            ? 'Rebuilt the search index.'
            : 'Queued search index jobs.';
        Runner::success($message);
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
