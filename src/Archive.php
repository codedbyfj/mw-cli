<?php

declare(strict_types=1);

namespace MwCli;

use PharData;
use PharException;
use UnexpectedValueException;

/**
 * Unpacks .zip and .tar.gz archives, for `mw package install` and `mw extension install`.
 */
final class Archive
{
    /**
     * Extracts the archive file into $dir. PharData tells the format by the file's extension.
     * $source names the archive in the error.
     */
    public static function extract(string $file, string $dir, string $source): void
    {
        try {
            (new PharData($file))->extractTo($dir);
        } catch (UnexpectedValueException | PharException $exception) {
            Runner::error("Can't extract '$source': " . rtrim($exception->getMessage(), '.') . '.');
        }
    }

    /**
     * The folder in $dir that holds the file: $dir itself, or the only folder at its top, as in
     * an archive of a repository. Null if neither does.
     */
    public static function root(string $dir, string $file): ?string
    {
        $found = (glob("$dir/$file") ?: glob("$dir/*/$file") ?: [])[0] ?? null;
        return $found === null ? null : dirname($found);
    }
}
