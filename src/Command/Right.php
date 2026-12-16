<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;
use MwCli\Formatter;
use MwCli\Groups;

/**
 * Lists the rights of user groups.
 *
 * Users get rights only from groups, so no command grants a single right.
 */
class Right extends Command
{
    /**
     * Lists the rights a group grants, sorted by name.
     *
     * Rights come from $wgGroupPermissions and $wgGroupInheritsPermissions, minus
     * $wgRevokePermissions. Implicit groups such as * and user are included.
     *
     * ## OPTIONS
     *
     * <group>
     * : Internal group name, e.g. sysop.
     *
     * [--limit=<n>]
     * : List at most this many rights.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * ## EXAMPLES
     *
     *     mw right list sysop
     *     mw right list '*' --format=json
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        $groups = new Groups($this->services());
        self::known([$args[0]], $groups->names($groups->members()), 'group');
        $rights = array_slice($groups->rights($args[0]), 0, $limit);
        Formatter::items(
            array_map(static fn (string $right): array => ['right' => $right], $rights),
            $assocArgs,
            ['right']
        );
    }
}
