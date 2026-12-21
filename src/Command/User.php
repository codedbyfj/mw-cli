<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\Auth\AuthManager;
use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Deferred\SiteStatsUpdate;
use MediaWiki\Extension\OATHAuth\OATHAuthServices;
use MediaWiki\Parser\Sanitizer;
use MediaWiki\RenameUser\RenameuserSQL;
use MediaWiki\Session\SessionManager;
use MediaWiki\Session\SessionManagerInterface;
use MediaWiki\Title\Title;
use MediaWiki\User\User as WikiUser;
use MediaWiki\User\UserGroupMembership;
use MediaWiki\User\UserNameUtils;
use MergeUser;
use MwCli\Command;
use MwCli\Format;
use MwCli\Formatter;
use MwCli\Groups;
use MwCli\Runner;
use StatusValue;
use stdClass;
use UserMergeLogger;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\LikeValue;
use Wikimedia\Rdbms\SelectQueryBuilder;

/**
 * Lists, shows, creates, changes and deletes user accounts, and manages their groups.
 */
class User extends Command
{
    public const GROUPS = [
        '2fa' => 'Manages two-factor authentication.',
    ];

    public const NAMES = [
        'addGroup' => 'add-group',
        'removeGroup' => 'remove-group',
        'assignGroups' => 'set-group',
        'listRights' => 'list-rights',
        'twoFaDisable' => '2fa disable',
    ];

    private const FIELDS = ['id', 'name', 'email', 'registration', 'groups', 'edits', 'realname'];

    /**
     * Lists user accounts, sorted by name.
     *
     * ## OPTIONS
     *
     * [--group=<group>]
     * : Only members of this group, e.g. sysop.
     *
     * [--prefix=<prefix>]
     * : Only names that start with this.
     *
     * [--limit=<n>]
     * : List at most this many users.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: id, name, email, registration, groups, edits,
     * realname.
     * Default: id, name, email, registration, groups.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw user list --group=sysop
     *     mw user list --prefix=Bot --field=name
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $db = $this->services()->getConnectionProvider()->getReplicaDatabase();
        $query = self::userQuery($db)->orderBy('user_name');
        if (isset($assocArgs['group'])) {
            $group = (string) $assocArgs['group'];
            $known = $this->services()->getUserGroupManager()->listAllGroups();
            // Groups removed from the config still count while users are in them.
            if (
                !in_array($group, $known, true)
                && $db->newSelectQueryBuilder()->select('1')->from('user_groups')
                    ->where(['ug_group' => $group])->andWhere(Groups::unexpired($db))
                    ->limit(1)->caller(__METHOD__)->fetchField() !== false
            ) {
                $known[] = $group;
            }
            self::known([$group], $known, 'group');
            $query->join('user_groups', null, 'ug_user = user_id')
                ->where(['ug_group' => $group])
                ->andWhere(Groups::unexpired($db));
        }
        if (isset($assocArgs['prefix'])) {
            $prefix = strtr((string) $assocArgs['prefix'], '_', ' ');
            $prefix = $this->services()->getContentLanguage()->ucfirst($prefix);
            $query->andWhere(
                $db->expr('user_name', IExpression::LIKE, new LikeValue($prefix, $db->anyString()))
            );
        }
        $this->applyLimit($query, $assocArgs);
        $rows = [];
        foreach ($query->fetchResultSet() as $row) {
            /** @var stdClass $row */
            $rows[(int) $row->user_id] = $row;
        }
        // The groups take a query of their own, so only when they are shown.
        // ids and count print no groups unless --fields or --field asks for them.
        $ids = in_array(Format::fromOption($assocArgs), [Format::Ids, Format::Count], true);
        $default = $ids ? '' : 'groups';
        $shown = isset($assocArgs['field']) ? [$assocArgs['field']]
            : array_map('trim', explode(',', (string) ($assocArgs['fields'] ?? $default)));
        $groups = in_array('groups', $shown, true) ? $this->groupsOf(array_keys($rows)) : [];
        $items = [];
        foreach ($rows as $id => $row) {
            $items[] = self::item($row, $groups[$id] ?? []);
        }
        Formatter::items($items, $assocArgs, ['id', 'name', 'email', 'registration', 'groups']);
    }

    /**
     * Shows one user account.
     *
     * ## OPTIONS
     *
     * <user>
     * : User name, or ID if no user has that name.
     *
     * [--format=<format>]
     * : table, json, csv or yaml.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: id, name, email, registration, groups, edits,
     * realname.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw user get Admin
     *     mw user get 1 --field=groups
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function get(array $args, array $assocArgs): void
    {
        $user = $this->existing($args[0]);
        // From the row: User::getEditCount() would write a missing count to the database. From
        // the primary, so a lagging replica can't report a just-created user as missing.
        $db = $this->services()->getConnectionProvider()->getPrimaryDatabase();
        $row = self::userQuery($db)->where(['user_id' => $user->getId()])->fetchRow();
        $row instanceof stdClass || Runner::error("User '{$user->getName()}' doesn't exist.");
        $groups = $this->services()->getUserGroupManager()
            ->getUserGroups($user, IDBAccessObject::READ_LATEST);
        Formatter::item(self::item($row, $groups), $assocArgs);
    }

    /**
     * Creates a user account.
     *
     * Without --password, the account has no password: the user can set one through
     * "Forgot your password?" if an email address is given, or an admin sets it later.
     *
     * ## OPTIONS
     *
     * <name>
     * : User name.
     *
     * [<email>]
     * : Email address.
     *
     * [--password]
     * : Read the password from stdin, so it doesn't show up in the shell history.
     *
     * [--porcelain]
     * : Print only the user ID, for scripts.
     *
     * ## EXAMPLES
     *
     *     mw user create Alice alice@example.org
     *     printf '%s' "$PASSWORD" | mw user create Bob --password
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function create(array $args, array $assocArgs): void
    {
        $user = $this->services()->getUserFactory()->newFromName($args[0], 'creatable')
            ?? Runner::error("Invalid user name '$args[0]'.");
        if ($user->isRegistered()) {
            Runner::error("User '{$user->getName()}' already exists.");
        }
        $email = $args[1] ?? '';
        if ($email !== '' && !Sanitizer::validateEmail($email)) {
            Runner::error("Invalid email address '$email'.");
        }
        $password = empty($assocArgs['password']) ? null : $this->password($user);

        $performer = $this->performer();
        // Through AuthManager, like createAndPromote.php, so the configured providers can act. It
        // also counts the new user in the site statistics. Its own log entry would name the new
        // user as the creator, so the entry is written below instead.
        $status = $this->services()->getAuthManager()->autoCreateUser(
            $user,
            AuthManager::AUTOCREATE_SOURCE_MAINT,
            false,
            false
        );
        // Rare (e.g. a provider refuses the name), so not tested, and kept to one line.
        // isGood(), not isOK(): an account that exists after all comes back OK with a warning.
        $status->isGood() || Runner::error($this->statusText($status));
        if ($password !== null) {
            $this->changePassword($user, $password);
        }
        if ($email !== '') {
            $user->setEmail($email);
            $user->saveSettings();
        }
        // As Special:CreateAccount logs an account made by someone else.
        $log = self::logEntry('newusers', 'create2');
        $log->setPerformer($performer);
        $log->setTarget($user->getUserPage());
        $log->setParameters(['4::userid' => $user->getId()]);
        $log->publish($log->insert());

        if (!empty($assocArgs['porcelain'])) {
            Runner::line((string) $user->getId());
            return;
        }
        Runner::success("Created user '{$user->getName()}' (ID {$user->getId()}).");
    }

    private function changePassword(WikiUser $user, string $password): void
    {
        $changed = $user->changeAuthenticationData([
            'username' => $user->getName(),
            'password' => $password,
            'retype' => $password,
        ]);
        // MediaWiki only applies the change when the status is good, not just OK.
        $changed->isGood()
            || Runner::error('Setting the password failed: ' . $this->statusText($changed));
    }

    /**
     * MediaWiki's session manager: a service since 1.44, and the singleton before it is
     * deprecated since 1.45.
     */
    private function sessionManager(): SessionManagerInterface
    {
        $legacy = version_compare(MW_VERSION, '1.45', '<');
        $services = $this->services();
        // One line, so it is covered whichever MediaWiki version runs the tests.
        $manager = $legacy ? SessionManager::singleton() : $services->getService('SessionManager');
        /** @var SessionManagerInterface $manager */
        return $manager;
    }

    /**
     * The password from stdin, checked against the password policy.
     */
    private function password(WikiUser $user): string
    {
        if (stream_isatty(STDIN)) {
            Runner::error('--password reads the password from stdin. Pipe it in.');
        }
        $password = rtrim((string) stream_get_contents(STDIN), "\r\n");
        if ($password === '') {
            Runner::error('Invalid password: empty.');
        }
        $valid = $user->checkPasswordValidity($password);
        if (!$valid->isGood()) {
            Runner::error('Invalid password: ' . $this->statusText($valid));
        }
        return $password;
    }

    /**
     * Changes a user's email address, real name or password.
     *
     * ## OPTIONS
     *
     * <user>
     * : User name, or ID if no user has that name.
     *
     * [--email=<email>]
     * : New email address. An empty value removes it.
     *
     * [--real-name=<name>]
     * : New real name. An empty value removes it.
     *
     * [--password]
     * : Read a new password from stdin, so it doesn't show up in the shell history.
     *
     * ## EXAMPLES
     *
     *     mw user update Alice --email=alice@example.org --real-name="Alice Example"
     *     printf '%s' "$PASSWORD" | mw user update Bob --password
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function update(array $args, array $assocArgs): void
    {
        $user = $this->existing($args[0]);
        $changes = isset($assocArgs['email']) || isset($assocArgs['real-name'])
            || !empty($assocArgs['password']);
        if (!$changes) {
            Runner::error('Pass --email, --real-name or --password.');
        }
        $email = isset($assocArgs['email']) ? (string) $assocArgs['email'] : null;
        if ($email !== null && $email !== '' && !Sanitizer::validateEmail($email)) {
            Runner::error("Invalid email address '$email'.");
        }
        // An email address or password would make it a normal account.
        if (($email !== null || !empty($assocArgs['password'])) && $user->isSystemUser()) {
            Runner::error(
                "User '{$user->getName()}' is a system user "
                    . "and can't have an email address or password."
            );
        }
        $password = empty($assocArgs['password']) ? null : $this->password($user);

        if ($password !== null) {
            $this->changePassword($user, $password);
            // Like a password reset: sessions and "remember me" logins with the old one end.
            $this->sessionManager()->invalidateSessionsForUser($user);
        }
        if ($email !== null) {
            $user->setEmail($email);
        }
        if (isset($assocArgs['real-name'])) {
            $user->setRealName((string) $assocArgs['real-name']);
        }
        if ($email !== null || isset($assocArgs['real-name'])) {
            $user->saveSettings();
        }
        Runner::success("Updated user '{$user->getName()}'.");
    }

    /**
     * Deletes user accounts.
     *
     * Without --reassign, only accounts that were never used: MediaWiki can't delete an account
     * with edits, uploads or log entries (other than its own creation), so this removes an
     * unused account the way maintenance/removeUnusedAccounts.php does.
     * With --reassign, any account: the UserMerge extension moves its edits, log entries and user
     * pages to another user, then deletes it, as Special:UserMerge does.
     *
     * ## OPTIONS
     *
     * <user>...
     * : User names, or IDs if no user has that name.
     *
     * [--reassign=<user>]
     * : Merge the accounts into this user before deleting them. Needs the UserMerge extension.
     *
     * [--yes]
     * : Don't ask for confirmation.
     *
     * ## EXAMPLES
     *
     *     mw user delete Spambot123 --yes
     *     mw user delete OldName --reassign=NewName
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function delete(array $args, array $assocArgs): void
    {
        $db = $this->services()->getConnectionProvider()->getPrimaryDatabase();
        $reassign = $assocArgs['reassign'] ?? null;
        $target = $reassign === null ? null : $this->mergeTarget((string) $reassign);
        $users = [];
        $actors = [];
        foreach ($args as $arg) {
            $user = $this->existing($arg);
            $users[$user->getId()] = $user;
            $target
                ? $this->checkMergeable($user, $target)
                : $actors[$user->getId()] = $this->deletableActor($db, $user);
        }
        $names = self::quoted(array_map(static fn (WikiUser $user): string => $user->getName(), $users));
        $question = (count($users) === 1 ? "Delete user $names" : "Delete users $names")
            . ($target ? " after merging into '{$target->getName()}'?" : '?');
        Runner::confirm($question, $assocArgs);
        if ($target) {
            $this->mergeAndDelete($users, $target);
            return;
        }

        $watchlist = $this->services()->getWatchedItemStore();
        $blocks = $this->services()->getDatabaseBlockStore();
        foreach ($users as $id => $user) {
            // Only expired blocks are left: an active one stopped the deletion above.
            $blocks->deleteBlocksMatchingConds(['bt_user' => $id]);
            $watchlist->clearUserWatchedItems($user) || $watchlist->clearUserWatchedItemsUsingJobQueue($user);
            $this->services()->getTalkPageNotificationManager()->removeUserHasNewMessages($user);
            $this->services()->getBotPasswordStore()->removeUserPasswords($user->getName());
            $this->deleteAccount($db, $user, $actors[$id]);
            // Just before the transaction commits (at once without one), as User::saveSettings() does.
            $user->clearSharedCache('changed');
            Runner::success("Deleted user '{$user->getName()}'.");
        }
        DeferredUpdates::addUpdate(SiteStatsUpdate::factory(['users' => -count($users)]));
    }

    /**
     * Lists the rights a user has through their groups.
     *
     * Rights come from $wgGroupPermissions, so they change with the user's groups.
     *
     * ## OPTIONS
     *
     * <user>
     * : User name, or ID if no user has that name.
     *
     * [--limit=<n>]
     * : List at most this many rights.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * ## EXAMPLES
     *
     *     mw user list-rights Alice
     *     mw user list-rights Alice --format=json
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function listRights(array $args, array $assocArgs): void
    {
        $user = $this->existing($args[0]);
        $rights = $this->services()->getPermissionManager()->getUserPermissions($user);
        sort($rights);
        // A user has a few dozen rights at most, so they are cut here, not in a query.
        $rights = array_slice($rights, 0, $this->limit($assocArgs));
        Formatter::items(
            array_map(static fn (string $right): array => ['right' => $right], $rights),
            $assocArgs,
            ['right']
        );
    }

    /**
     * Adds a user to groups.
     *
     * The change is logged in the user rights log, by the user from --user.
     *
     * ## OPTIONS
     *
     * <user>
     * : User name, or ID if no user has that name.
     *
     * <group>...
     * : Groups, e.g. sysop or bureaucrat.
     *
     * [--reason=<reason>]
     * : Reason for the user rights log.
     *
     * ## EXAMPLES
     *
     *     mw user add-group Alice sysop
     *     mw user add-group Bot bot --reason="Approved bot"
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function addGroup(array $args, array $assocArgs): void
    {
        [$user, $before, $groups] = $this->groupArgs($args, true);
        foreach (array_intersect($groups, $before) as $group) {
            Runner::warning("User '{$user->getName()}' is already in group '$group'.");
        }
        $this->saveGroups($user, array_diff($groups, $before), [], $assocArgs);
    }

    /**
     * Removes a user from groups.
     *
     * The change is logged in the user rights log, by the user from --user.
     *
     * ## OPTIONS
     *
     * <user>
     * : User name, or ID if no user has that name.
     *
     * <group>...
     * : Groups, e.g. sysop or bureaucrat.
     *
     * [--reason=<reason>]
     * : Reason for the user rights log.
     *
     * ## EXAMPLES
     *
     *     mw user remove-group Alice sysop
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function removeGroup(array $args, array $assocArgs): void
    {
        [$user, $before, $groups] = $this->groupArgs($args, false);
        foreach (array_diff($groups, $before) as $group) {
            Runner::warning("User '{$user->getName()}' isn't in group '$group'.");
        }
        $this->saveGroups($user, [], array_intersect($groups, $before), $assocArgs);
    }

    /**
     * Renames a user account.
     *
     * The user page, the user talk page and their subpages move to the new name and leave
     * redirects behind, as on Special:RenameUser by default. The rename log names the user from
     * --user as the one who renamed the account.
     *
     * ## OPTIONS
     *
     * <user>
     * : User name, or ID if no user has that name.
     *
     * <new-name>
     * : New user name.
     *
     * [--reason=<reason>]
     * : Reason for the rename log.
     *
     * ## EXAMPLES
     *
     *     mw user rename Alice Alicia --reason='Asked for it'
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function rename(array $args, array $assocArgs): void
    {
        $user = $this->existing($args[0]);
        $old = $user->getName();
        if ($user->isSystemUser() || $user->isTemp()) {
            $kind = $user->isTemp() ? 'a temporary account' : 'a system user';
            Runner::error("User '$old' is $kind and can't be renamed.");
        }
        $new = $this->newName($user, $args[1]);
        // A local rename would detach the account from its global account.
        $central = $this->services()->getCentralIdLookupFactory()->getNonLocalLookup();
        $attached = $central?->isAttached($user);
        $attached && Runner::error("User '$old' belongs to a global account, so rename it there.");
        $this->failIfReadOnly();
        $performer = $this->performer();
        // MediaWiki would log the rename under the old name, which then no longer exists.
        if ($performer->getId() === $user->getId()) {
            Runner::error("User '$old' runs the rename (--user), so it can't be renamed.");
        }
        // Last, as on Special:RenameUser: extensions can refuse the rename here.
        $hooks = $this->services()->getHookContainer();
        $allowed = $hooks->run('RenameUserAbort', [$user->getId(), $old, $new]);
        $allowed || Runner::error("An extension refused to rename user '$old'.");
        $renamer = new RenameuserSQL($old, $new, $user->getId(), $performer, [
            'reason' => (string) ($assocArgs['reason'] ?? ''),
        ]);
        // rename() returns a bool and is deprecated since 1.44, renameUser() returns a status.
        $result = $renamer->{version_compare(MW_VERSION, '1.44', '<') ? 'rename' : 'renameUser'}();
        $renamed = is_bool($result) ? $result : $result->isOK();
        $renamed || Runner::error("Renaming user '$old' failed.");
        // RenameuserSQL only renames the account. 1.43 has no RenameUserFactory, so the user
        // pages are moved here.
        $titles = $this->services()->getTitleFactory();
        $oldPage = $titles->makeTitle(NS_USER, $old);
        $newPage = $titles->makeTitle(NS_USER, $new);
        $this->moveUserPages($performer, $oldPage, $newPage);
        $this->moveUserPages($performer, $oldPage->getTalkPage(), $newPage->getTalkPage());
        Runner::success("Renamed user '$old' to '$new'.");
    }

    /**
     * The new name for a rename, as MediaWiki stores it, or fails if it's invalid or taken.
     */
    private function newName(WikiUser $user, string $input): string
    {
        // Creatable names leave out those reserved for temporary accounts.
        $new = (string) $this->services()->getUserNameUtils()
            ->getCanonical($input, UserNameUtils::RIGOR_CREATABLE);
        if ($new === '') {
            Runner::error("Invalid user name '$input'.");
        }
        $taken = $this->services()->getUserIdentityLookup()
            ->getUserIdentityByName($new, IDBAccessObject::READ_LATEST);
        if ($taken) {
            Runner::error($taken->getId() === $user->getId()
                ? "User '{$user->getName()}' already has that name."
                : "User '$new' already exists.");
        }
        return $new;
    }

    /**
     * Moves a user or user talk page and then its subpages. A page that can't be moved gets a
     * warning. If that's the page itself, its subpages stay where they are, as in MediaWiki 1.44
     * and later.
     */
    private function moveUserPages(WikiUser $performer, Title $from, Title $to): void
    {
        $move = $this->services()->getMovePageFactory()->newMovePage($from, $to);
        $move->setMaximumMovedPages(-1);
        $reason = RequestContext::getMain()
            ->msg('renameuser-move-log', $from->getText(), $to->getText())
            ->inContentLanguage()->text();
        $status = $from->exists() ? $move->move($performer, $reason, true) : StatusValue::newGood();
        $results = [$from->getPrefixedText() => $status];
        if ($status->isOK()) {
            // No value if the namespace has no subpages.
            $results += $move->moveSubpages($performer, $reason, true)->getValue() ?? [];
        }
        foreach ($results as $page => $result) {
            if (!$result->isOK()) {
                $what = $result === $status
                    ? "Page '$page' and its subpages weren't"
                    : "Page '$page' wasn't";
                Runner::warning("$what moved: " . $this->statusText($result));
            }
        }
    }

    /**
     * Sets a user's groups: adds the given ones and removes all others.
     *
     * The change is logged in the user rights log, by the user from --user.
     *
     * ## OPTIONS
     *
     * <user>
     * : User name, or ID if no user has that name.
     *
     * [<group>...]
     * : Groups the user should be in. None removes the user from all groups.
     *
     * [--reason=<reason>]
     * : Reason for the user rights log.
     *
     * [--yes]
     * : Don't ask for confirmation before removing all groups.
     *
     * ## EXAMPLES
     *
     *     mw user set-group Alice sysop bureaucrat
     *     mw user set-group Alice --yes
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function assignGroups(array $args, array $assocArgs): void
    {
        [$user, $before, $groups] = $this->groupArgs($args, false);
        $add = array_diff($groups, $before);
        $remove = array_diff($before, $groups);
        if (!$add && !$remove) {
            Runner::warning("User '{$user->getName()}' already has exactly these groups.");
        }
        // Easy to do by mistake, e.g. with an empty variable in a script.
        if (!$groups && $before) {
            Runner::confirm("Remove user '{$user->getName()}' from all groups?", $assocArgs);
        }
        $this->saveGroups($user, $add, $remove, $assocArgs, true);
    }

    /**
     * Disables two-factor authentication for a user through OATHAuth.
     *
     * Removes all registered two-factor devices for the user and invalidates their active
     * sessions.
     *
     * ## OPTIONS
     *
     * <user>
     * : User name or ID.
     *
     * [--reason=<reason>]
     * : Reason for the OATHAuth log.
     *
     * ## EXAMPLES
     *
     *     mw user 2fa disable Alice
     *     mw user 2fa disable Alice --reason='Lost device'
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function twoFaDisable(array $args, array $assocArgs): void
    {
        if (!$this->services()->getExtensionRegistry()->isLoaded('OATHAuth')) {
            Runner::error('mw user 2fa disable needs the OATHAuth extension.');
        }
        $this->failIfReadOnly();
        $user = $this->existing($args[0]);
        $repo = OATHAuthServices::getInstance($this->services())->getUserRepository();
        $oathUser = $repo->findByUser($user);
        if (!$oathUser->isTwoFactorAuthEnabled()) {
            Runner::error(
                "User '{$user->getName()}' doesn't have two-factor authentication enabled."
            );
        }
        $performer = $this->performer();
        // OATHAuth logs the client of the change, an IP address on the web. A command has none, so
        // it names the performer, as OATHAuth's own maintenance script names itself.
        $repo->removeAll($oathUser, $performer->getName(), false);
        // Ends the user's sessions, as that maintenance script does, so that no session opened with
        // the lost device stays valid.
        $this->sessionManager()->invalidateSessionsForUser($user);
        $log = self::logEntry('oath', 'disable-other');
        $log->setPerformer($performer);
        $log->setTarget($user->getUserPage());
        $log->setComment((string) ($assocArgs['reason'] ?? ''));
        $log->publish($log->insert());
        Runner::success("Disabled two-factor authentication for '{$user->getName()}'.");
    }

    /**
     * The user, their current groups and the checked group arguments.
     *
     * @param string[] $args The user, then the groups.
     * @return array{0: WikiUser, 1: string[], 2: string[]}
     */
    private function groupArgs(array $args, bool $configuredOnly): array
    {
        $user = $this->existing(array_shift($args) ?? '');
        // UserGroupManager throws for them. Rare, so kept to one line.
        $user->isTemp() && Runner::error("User '{$user->getName()}' is a temporary account.");
        $manager = $this->services()->getUserGroupManager();
        // From the primary, like the writes, so a lagging replica can't misreport them.
        $before = $manager->getUserGroups($user, IDBAccessObject::READ_LATEST);
        // A group removed from the config can still be removed from a user who has it.
        $known = $configuredOnly ? $manager->listAllGroups() : [...$manager->listAllGroups(), ...$before];
        return [$user, $before, self::known($args, $known, 'group')];
    }

    /**
     * Adds and removes groups, logs it in the user rights log and reports what changed.
     *
     * @param string[] $add
     * @param string[] $remove
     * @param array<string,string|bool> $assocArgs
     */
    private function saveGroups(
        WikiUser $user,
        array $add,
        array $remove,
        array $assocArgs,
        bool $set = false
    ): void {

        if (!$add && !$remove) {
            return;
        }
        // Before the first write: an invalid --user fails here, not after the groups changed.
        $performer = $this->performer();
        $manager = $this->services()->getUserGroupManager();
        $old = $manager->getUserGroupMemberships($user, IDBAccessObject::READ_LATEST);
        // A hook can refuse a change, so only what changed is logged and reported.
        $added = array_filter($add, static fn (string $group): bool
            => $manager->addUserToGroup($user, $group));
        $removed = array_filter($remove, static fn (string $group): bool
            => $manager->removeUserFromGroup($user, $group));
        $name = $user->getName();
        foreach ([...array_diff($add, $added), ...array_diff($remove, $removed)] as $group) {
            Runner::warning("A hook stopped the change of group '$group' for user '$name'.");
        }
        // A hook refusing every change is rare and not tested, so kept to one line.
        ($added || $removed) || Runner::error("No group of user '$name' was changed.");

        $new = $manager->getUserGroupMemberships($user, IDBAccessObject::READ_LATEST);
        $after = array_keys($new);
        // With the expiries, as Special:UserRights logs them.
        $expiries = static fn (array $memberships): array => array_map(
            static fn (UserGroupMembership $membership): array
                => ['expiry' => $membership->getExpiry()],
            array_values($memberships)
        );
        $log = self::logEntry('rights', 'rights');
        $log->setPerformer($performer);
        $log->setTarget($user->getUserPage());
        $log->setComment((string) ($assocArgs['reason'] ?? ''));
        $log->setParameters([
            '4::oldgroups' => array_keys($old),
            '5::newgroups' => $after,
            'oldmetadata' => $expiries($old),
            'newmetadata' => $expiries($new),
        ]);
        $log->publish($log->insert());

        $list = static fn (array $groups): string => (count($groups) === 1 ? 'group ' : 'groups ')
            . self::quoted($groups);
        if (!$set && !$removed) {
            Runner::success("Added user '$name' to " . $list($added) . '.');
            return;
        }
        if (!$set) {
            Runner::success("Removed user '$name' from " . $list($removed) . '.');
            return;
        }
        sort($after);
        Runner::success("Set the groups of user '$name' to "
            . ($after ? self::quoted($after) : 'none') . '.');
    }

    /**
     * The user that --reassign merges into, once UserMerge is known to be loaded and to allow
     * deleting.
     */
    private function mergeTarget(string $name): WikiUser
    {
        if (!class_exists('MergeUser')) {
            Runner::error('--reassign needs the UserMerge extension.');
        }
        if (!$this->services()->getMainConfig()->get('UserMergeEnableDelete')) {
            Runner::error('UserMerge has deleting accounts turned off ($wgUserMergeEnableDelete).');
        }
        $target = $this->existing($name);
        if ($target->isSystemUser()) {
            Runner::error(
                "User '{$target->getName()}' is a system user and can't take over accounts."
            );
        }
        return $target;
    }

    /**
     * Fails if UserMerge mustn't merge this user into the target, as Special:UserMerge checks.
     */
    private function checkMergeable(WikiUser $user, WikiUser $target): void
    {
        $name = $user->getName();
        if ($user->getId() === $target->getId()) {
            Runner::error("User '$name' can't be merged into itself.");
        }
        if ($user->isSystemUser()) {
            Runner::error("User '$name' is a system user and can't be deleted.");
        }
        // UserMerge would log the merge under an account it just deleted. Without --user, the
        // performer is a system user, which the check above refuses.
        if ($this->cli->flag('user') !== null && $user->getId() === $this->performer()->getId()) {
            Runner::error("User '$name' runs the merge (--user), so it can't be merged.");
        }
        $protected = (array) $this->services()->getMainConfig()->get('UserMergeProtectedGroups');
        $groups = $this->services()->getUserGroupManager()
            ->getUserGroups($user, IDBAccessObject::READ_LATEST);
        if (array_intersect($groups, $protected)) {
            Runner::error(
                "User '$name' is in a group UserMerge protects (\$wgUserMergeProtectedGroups)."
            );
        }
    }

    /**
     * Merges each user into the target and deletes it, through UserMerge.
     *
     * @param array<int,WikiUser> $users
     */
    private function mergeAndDelete(array $users, WikiUser $target): void
    {
        $performer = $this->performer();
        // UserMerge 1.44+ has namespaced classes and keeps the old global names as aliases.
        $namespaced = 'MediaWiki\\Extension\\UserMerge\\MergeUser';
        $namespacedLogger = 'MediaWiki\\Extension\\UserMerge\\UserMergeLogger';
        /** @var class-string<MergeUser> $mergeClass */
        $mergeClass = class_exists($namespaced) ? $namespaced : 'MergeUser';
        /** @var class-string<UserMergeLogger> $loggerClass */
        $loggerClass = class_exists($namespacedLogger) ? $namespacedLogger : 'UserMergeLogger';
        // UserMerge's summaries for page moves and deletions are saved in the wiki, so they keep
        // the wiki's language.
        $context = RequestContext::getMain();
        foreach ($users as $user) {
            /** @var MergeUser $merge */
            $merge = new $mergeClass(
                $user,
                $target,
                new $loggerClass(),
                $this->services()->getDatabaseBlockStore()
            );
            $merge->merge($performer, __METHOD__);
            $failed = $merge->delete($performer, [$context, 'msg']);
            // A failed page move is rare and not tested, so the warning is one statement.
            $unmoved = self::quoted(array_keys($failed));
            $failed && Runner::warning("Couldn't move pages $unmoved; they stay where they are.");
            $name = $user->getName();
            Runner::success("Merged user '$name' into '{$target->getName()}' and deleted it.");
        }
    }

    /**
     * The actor ID of a user that can be deleted (null if it never acted), or fails.
     */
    private function deletableActor(IDatabase $db, WikiUser $user): ?int
    {
        $name = $user->getName();
        if ($user->isSystemUser()) {
            Runner::error("User '$name' is a system user and can't be deleted.");
        }
        $actor = $db->newSelectQueryBuilder()->select('actor_id')->from('actor')
            ->where(['actor_user' => $user->getId()])->caller(__METHOD__)->fetchField();
        $actor = $actor === false ? null : (int) $actor;
        if (self::used($db, $user, $actor)) {
            Runner::error("User '$name' has edits, uploads or log entries, "
                . "so it can't be deleted. Block it instead.");
        }
        // Deleting it would leave the block without its user. Expired blocks don't count.
        if ($this->services()->getBlockManager()->getBlock($user, null, false) !== null) {
            Runner::error("User '$name' is blocked, so it can't be deleted.");
        }
        return $actor;
    }

    /**
     * Whether the user has stashed uploads, or its actor has edits, uploads or log entries
     * other than its own account creation.
     */
    private static function used(IDatabase $db, WikiUser $user, ?int $actor): bool
    {
        // The upload stash refers to the user, not the actor.
        $stashed = $db->newSelectQueryBuilder()->select('1')->from('uploadstash')
            ->where(['us_user' => $user->getId()])->limit(1)->caller(__METHOD__)->fetchField();
        if ($stashed !== false) {
            return true;
        }
        // An account that never acted has no actor; 0 then matches no rows.
        $actor ??= 0;
        $checks = [
            'revision' => 'rev',
            'archive' => 'ar',
            'image' => 'img',
            'oldimage' => 'oi',
            'filearchive' => 'fa',
        ];
        // MediaWiki 1.44+ has the new file schema, which can hold file revisions.
        $checks += version_compare(MW_VERSION, '1.44', '>=') ? ['filerevision' => 'fr'] : [];
        foreach ($checks as $table => $prefix) {
            $found = $db->newSelectQueryBuilder()->select('1')->from($table)
                ->where(["{$prefix}_actor" => $actor])->limit(1)->caller(__METHOD__)->fetchField();
            if ($found !== false) {
                return true;
            }
        }
        // Creating other accounts counts: their entries would keep the actor alive.
        $own = 'NOT (' . $db->makeList(self::creationEntries($user), IDatabase::LIST_AND) . ')';
        return $db->newSelectQueryBuilder()->select('1')->from('logging')
            ->where(['log_actor' => $actor, $own])
            ->limit(1)->caller(__METHOD__)->fetchField() !== false;
    }

    /**
     * Conditions for the account's own creation log entries, whoever created it.
     *
     * @return array<string,int|string>
     */
    private static function creationEntries(WikiUser $user): array
    {
        return [
            'log_type' => 'newusers',
            'log_namespace' => NS_USER,
            'log_title' => $user->getUserPage()->getDBkey(),
        ];
    }

    /**
     * Removes an unused account, like maintenance/removeUnusedAccounts.php, with the rows
     * extensions name through UserMerge's hooks, as UserMerge deletes an account.
     */
    private function deleteAccount(IDatabase $db, WikiUser $user, ?int $actor): void
    {
        // An extension can name another database for its table, as [field, 'db' => IDatabase].
        /** @var array<string,string|array{0: string, db?: IDatabase}> $rows */
        $rows = [
            'user_groups' => 'ug_user',
            'user_properties' => 'up_user',
            'user_former_groups' => 'ufg_user',
        ];
        $hooks = $this->services()->getHookContainer();
        // Handlers of UserMerge's hooks may need its interfaces, so only with UserMerge loaded.
        $userMerge = class_exists('MergeUser');
        $userMerge && $hooks->run('UserMergeAccountDeleteTables', [&$rows]);
        $rows['user'] = 'user_id';
        foreach ($rows as $table => $field) {
            [$tableDb, $field] = is_array($field)
                ? [$field['db'] ?? $db, $field[0]] : [$db, $field];
            $tableDb->newDeleteQueryBuilder()->deleteFrom($table)
                ->where([$field => $user->getId()])->caller(__METHOD__)->execute();
        }
        $logIds = $db->newSelectQueryBuilder()->select('log_id')->from('logging')
            ->where(self::creationEntries($user))->caller(__METHOD__)->fetchFieldValues();
        if ($logIds) {
            $logRows = [
                'logging' => 'log_id',
                'log_search' => 'ls_log_id',
                'recentchanges' => 'rc_logid',
            ];
            foreach ($logRows as $table => $field) {
                $db->newDeleteQueryBuilder()->deleteFrom($table)->where([$field => $logIds])
                    ->caller(__METHOD__)->execute();
            }
        }
        // Nothing refers to the actor any more: used() refused accounts with other entries, and
        // blocking someone writes a log entry.
        $db->newDeleteQueryBuilder()->deleteFrom('actor')->where(['actor_id' => $actor ?? 0])
            ->caller(__METHOD__)->execute();
        $userMerge && $hooks->run('DeleteAccount', [&$user]);
    }

    /**
     * A registered user by name or ID, or fails.
     */
    private function existing(string $name): WikiUser
    {
        return $this->registeredUser($name) ?? Runner::error("User '$name' doesn't exist.");
    }

    private static function userQuery(IReadableDatabase $db): SelectQueryBuilder
    {
        return $db->newSelectQueryBuilder()
            ->select([
                'user_id',
                'user_name',
                'user_registration',
                'user_editcount',
                'user_email',
                'user_real_name',
            ])
            ->from('user')
            ->caller(__METHOD__);
    }

    /**
     * The current groups of these users, in one query.
     *
     * @param int[] $ids
     * @return array<int,string[]>
     */
    private function groupsOf(array $ids): array
    {
        $db = $this->services()->getConnectionProvider()->getReplicaDatabase();
        $groups = [];
        // Batches keep the IN list within database limits on big wikis.
        foreach (array_chunk($ids, 1000) as $batch) {
            $result = $db->newSelectQueryBuilder()
                ->select(['ug_user', 'ug_group'])
                ->from('user_groups')
                ->where(['ug_user' => $batch])
                ->andWhere(Groups::unexpired($db))
                ->orderBy(['ug_user', 'ug_group'])
                ->caller(__METHOD__)
                ->fetchResultSet();
            foreach ($result as $row) {
                /** @var stdClass $row */
                $groups[(int) $row->ug_user][] = $row->ug_group;
            }
        }
        return $groups;
    }

    /**
     * The output fields for a user row.
     *
     * @param string[] $groups
     * @return array<string,mixed>
     */
    private static function item(stdClass $row, array $groups): array
    {
        sort($groups);
        return array_combine(self::FIELDS, [
            (int) $row->user_id,
            $row->user_name,
            (string) $row->user_email,
            self::timestamp($row->user_registration),
            implode(', ', $groups),
            (int) $row->user_editcount,
            (string) $row->user_real_name,
        ]);
    }
}
