<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;

/**
 * Opens an interactive PHP shell with MediaWiki loaded.
 */
class Shell extends Command
{
    // maintenance/shell.php and maintenance/eval.php load MediaWiki themselves.
    public const NEEDS_WIKI = false;

    /**
     * Opens an interactive PHP shell with MediaWiki loaded.
     *
     * Runs `maintenance/shell.php` (PsySH) when `vendor/psy/psysh` is installed, or falls back to
     * `maintenance/eval.php`.
     *
     * ## OPTIONS
     *
     * [--basic]
     * : Always use `maintenance/eval.php` instead of PsySH.
     *
     * ## EXAMPLES
     *
     *     mw shell
     *     mw shell --basic
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function __invoke(array $args, array $assocArgs): void
    {
        $hasPsysh = empty($assocArgs['basic'])
            && is_dir($this->cli->wikiPath() . '/vendor/psy/psysh');
        $this->maintenance([$hasPsysh ? 'shell' : 'eval'], true);
    }
}
