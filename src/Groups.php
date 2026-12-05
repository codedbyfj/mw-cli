<?php

declare(strict_types=1);

namespace MwCli;

use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IReadableDatabase;

/**
 * User groups: which exist, who is in them and what they grant. Used by `mw user`, `mw group`
 * and `mw right`.
 */
final class Groups
{
    public function __construct(private readonly MediaWikiServices $services)
    {
    }

    /**
     * A condition for memberships that haven't expired.
     */
    public static function unexpired(IReadableDatabase $db): string
    {
        // A string: PHPStan can't read the operator types that Expression::or() declares.
        return 'ug_expiry IS NULL OR ug_expiry >= ' . $db->addQuotes($db->timestamp());
    }

    /**
     * The number of current members of each group that has any.
     *
     * @return array<string|int,int|string> Numeric group names are int keys.
     */
    public function members(): array
    {
        $db = $this->services->getConnectionProvider()->getReplicaDatabase();
        $result = $db->newSelectQueryBuilder()
            ->select(['ug_group', 'members' => 'COUNT(*)'])
            ->from('user_groups')
            // Rows of deleted users don't count, as in `mw user list --group`.
            ->join('user', null, 'user_id = ug_user')
            ->where(self::unexpired($db))
            ->groupBy('ug_group')
            ->caller(__METHOD__)
            ->fetchResultSet();
        return array_column(iterator_to_array($result), 'members', 'ug_group');
    }

    /**
     * All group names, sorted: configured, implicit, and those removed from the config that
     * still have members.
     *
     * @param array<string|int,int|string> $members
     * @return string[]
     */
    public function names(array $members): array
    {
        $manager = $this->services->getUserGroupManager();
        $all = [...$manager->listAllGroups(), ...$manager->listAllImplicitGroups()];
        $names = array_unique(array_map('strval', [...$all, ...array_keys($members)]));
        sort($names, SORT_STRING | SORT_FLAG_CASE);
        return $names;
    }

    /**
     * The rights a group grants, sorted.
     *
     * @return string[]
     */
    public function rights(string $group): array
    {
        $rights = $this->services->getGroupPermissionsLookup()->getGroupPermissions([$group]);
        sort($rights);
        return $rights;
    }
}
