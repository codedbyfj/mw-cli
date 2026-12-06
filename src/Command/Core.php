<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;
use MwCli\Runner;

/**
 * Maintains the MediaWiki installation.
 */
class Core extends Command
{
    // maintenance/update.php loads MediaWiki itself.
    public const NEEDS_WIKI = false;

    public const NAMES = ['updateDb' => 'update-db'];

    /**
     * Updates the database after an upgrade of MediaWiki or an extension.
     *
     * Runs maintenance/update.php, which changes the database schema and migrates data as
     * needed. Asks first.
     *
     * ## OPTIONS
     *
     * [--yes]
     * : Update without asking.
     *
     * ## EXAMPLES
     *
     *     mw core update-db
     *     mw core update-db --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function updateDb(array $args, array $assocArgs): void
    {
        // Fails outside a wiki before asking.
        $this->cli->wikiPath();
        Runner::confirm('Update the database?', $assocArgs);
        // We asked already, so the script's own five-second countdown isn't needed.
        $this->maintenance(['update', '--quick']);
        Runner::success('Updated the database.');
    }
}
