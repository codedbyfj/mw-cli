<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;

/**
 * Opens an interactive PHP shell with MediaWiki loaded.
 */
class Shell extends Command
{
    // maintenance/eval.php loads MediaWiki itself and needs no dev dependencies.
    public const NEEDS_WIKI = false;

    /**
     * Opens an interactive PHP shell with MediaWiki loaded.
     *
     * Runs maintenance/eval.php so you can inspect services, config, and pages interactively.
     *
     * ## EXAMPLES
     *
     *     mw shell
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function __invoke(array $args, array $assocArgs): void
    {
        $this->maintenance(['eval']);
    }
}
