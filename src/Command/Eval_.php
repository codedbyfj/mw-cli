<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;
use MwCli\ExitException;
use MwCli\Runner;
use Throwable;

/**
 * Runs PHP code with MediaWiki loaded.
 */
// phpcs:ignore Squiz.Classes.ValidClassName.NotCamelCaps -- `eval` is reserved; Runner drops the _.
class Eval_ extends Command
{
    /**
     * Executes arbitrary PHP code with MediaWiki loaded.
     *
     * Code runs inside a method, so global variables such as `$wgSitename` need `global
     * $wgSitename;`. Writes made before an exception are kept.
     *
     * ## OPTIONS
     *
     * <php-code>
     * : PHP code to execute, or `-` to read from stdin (leading `#!` and `<?php` are stripped).
     *
     * ## EXAMPLES
     *
     *     mw eval 'echo 1 + 2, "\n";'
     *     mw eval 'global $wgSitename; echo "$wgSitename\n";'
     *     mw eval - < script.php
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function __invoke(array $args, array $assocArgs): void
    {
        $code = $args[0] === '-' ? (string) file_get_contents('php://stdin') : $args[0];
        $code = preg_replace(
            '/^(?:#![^\r\n]*\r?\n)?\s*<\?php(?=\s|$)\r?\n?/i',
            '',
            $code
        ) ?? $code;
        try {
            // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Executing PHP code is this command's job.
            eval($code);
        } catch (ExitException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // On the command line MediaWiki commits each write right away, so a rollback here
            // couldn't undo them; it would only drop the deferred updates (link tables, search
            // index) of edits that are already saved. Ending normally keeps both in step.
            $message = $exception->getMessage();
            Runner::error($message !== '' ? $message : $exception::class);
        }
    }
}
