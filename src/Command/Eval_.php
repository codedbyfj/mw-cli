<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;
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
     * Use `-` to read the PHP code from stdin.
     *
     * ## OPTIONS
     *
     * <php-code>
     * : PHP code to execute, or `-` to read from stdin.
     *
     * ## EXAMPLES
     *
     *     mw eval 'echo 1 + 2, "\n";'
     *     echo 'echo 1 + 2, "\n";' | mw eval -
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function __invoke(array $args, array $assocArgs): void
    {
        $code = $args[0] === '-' ? (string) file_get_contents('php://stdin') : $args[0];
        try {
            // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Executing PHP code is this command's job.
            eval($code);
        } catch (Throwable $exception) {
            Runner::error($exception->getMessage());
        }
    }
}
