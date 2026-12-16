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
     * Runs CirrusSearch's ForceSearchIndex.php. Without --from or --to it reindexes every page,
     * after asking. For its other options, run `mw maint CirrusSearch:ForceSearchIndex`.
     *
     * ## OPTIONS
     *
     * [--from=<id>]
     * : Start at this page ID.
     *
     * [--to=<id>]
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
     *     mw search index --from=1 --to=100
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

        $from = self::positiveInt($assocArgs, 'from');
        $to = self::positiveInt($assocArgs, 'to');
        if ($from !== null && $to !== null && $from > $to) {
            Runner::error('--from cannot be greater than --to.');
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
