<?php

declare(strict_types=1);

namespace MwCli;

use DateTimeImmutable;
use DateTimeZone;
use ManualLogEntry;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\Content;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\RequestContext;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\PageIdentity;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\User\UserNameUtils;
use SMW\Query\QueryProcessor;
use StatusValue;
use Wikimedia\Diff\Diff;
use Wikimedia\Diff\UnifiedDiffFormatter;
use Wikimedia\ParamValidator\TypeDef\ExpiryDef;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\LikeValue;
use Wikimedia\Rdbms\SelectQueryBuilder;

/**
 * Base for classes in src/Command/. The file name is the command name (SearchReplace.php is
 * `mw search-replace`). Public methods are subcommands, or the class has __invoke() and none.
 * Each takes (array $args, array $assocArgs) and documents its options in its docblock, see
 * Synopsis.
 */
abstract class Command
{
    /** False for commands that run without loading MediaWiki. */
    public const NEEDS_WIKI = true;

    /**
     * Descriptions of subcommand groups for help, e.g. ['category' => '…'] for `page category`.
     *
     * @var array<string,string>
     */
    public const GROUPS = [];

    /**
     * Subcommand names with a hyphen, e.g. ['addGroup' => 'add-group'] for `mw user add-group`.
     * Other camelCase methods are subcommands of several words: categoryList is
     * `mw page category list`.
     *
     * @var array<string,string>
     */
    public const NAMES = [];

    private ?User $performer = null;

    public function __construct(protected Runner $cli)
    {
    }

    protected function services(): MediaWikiServices
    {
        return MediaWikiServices::getInstance();
    }

    /**
     * The user from --user (name, or ID if no user has that name), or MediaWiki's
     * "Maintenance script" system user.
     */
    public function performer(): User
    {
        $this->performer ??= $this->findPerformer();
        return $this->performer;
    }

    /**
     * MediaWiki's message for a status that isn't OK, in English like mw's own messages.
     * The user language stays as configured for everything else (e.g. formatted results).
     *
     * A template, not StatusValue<mixed>: StatusValue only became generic after 1.43.
     *
     * @template T of StatusValue
     * @param T $status
     */
    protected function statusText(StatusValue $status): string
    {
        $context = new DerivativeContext(RequestContext::getMain());
        $context->setLanguage('en');
        return $this->services()->getFormatterFactory()->getStatusFormatter($context)
            ->getMessage($status)->text();
    }

    private function findPerformer(): User
    {
        $name = $this->cli->flag('user');
        if ($name === null) {
            // No service replaces this in 1.43, and it isn't deprecated.
            return User::newSystemUser(User::MAINTENANCE_SCRIPT_USER, ['steal' => true])
                ?? Runner::error("Can't create the '" . User::MAINTENANCE_SCRIPT_USER . "' user.");
        }
        return $this->registeredUser($name) ?? Runner::error("Invalid user '$name'.");
    }

    /**
     * The registered user with this name, or with this ID if no user has that name.
     */
    protected function registeredUser(string $name): ?User
    {
        // The lookup, unlike UserFactory::newFromId(), returns null for IDs that don't exist. From
        // the primary, so a lagging replica can't hide a user that was just created.
        $lookup = $this->services()->getUserIdentityLookup();
        $user = $lookup->getUserIdentityByName($name, IDBAccessObject::READ_LATEST);
        if (!$user?->isRegistered() && ctype_digit($name)) {
            $user = $lookup->getUserIdentityByUserId((int) $name, IDBAccessObject::READ_LATEST);
        }
        return $user?->isRegistered()
            ? $this->services()->getUserFactory()->newFromUserIdentity($user)
            : null;
    }

    /**
     * A new log entry. MediaWiki 1.44 moved ManualLogEntry into MediaWiki\Logging and keeps the
     * old global name only as a deprecated alias, while 1.43 has only the global name. The
     * return type is in the docblock only, so nothing at runtime depends on the alias.
     *
     * @return ManualLogEntry
     */
    // phpcs:ignore Syde.Functions.ReturnTypeDeclaration.NoReturnType -- See the docblock.
    protected static function logEntry(string $type, string $action)
    {
        $namespaced = 'MediaWiki\\Logging\\ManualLogEntry';
        /** @var class-string<ManualLogEntry> $class */
        $class = class_exists($namespaced) ? $namespaced : 'ManualLogEntry';
        return new $class($type, $action);
    }

    /**
     * A replica of the database with the link tables. After 1.43 they can have a database of
     * their own.
     */
    protected function linksDatabase(): IReadableDatabase
    {
        $domain = 'MediaWiki\\Deferred\\LinksUpdate\\LinksTable::VIRTUAL_DOMAIN';
        return $this->services()->getConnectionProvider()
            ->getReplicaDatabase(defined($domain) ? constant($domain) : false);
    }

    /**
     * The names without duplicates, if all are known, or fails naming the unknown ones.
     *
     * @param string[] $names
     * @param string[] $known
     * @param string $what What the names are, such as 'group'.
     * @return string[]
     */
    protected static function known(array $names, array $known, string $what): array
    {
        $unknown = array_diff($names, $known);
        if ($unknown) {
            $known = array_unique($known);
            sort($known);
            $what .= count($unknown) === 1 ? '' : 's';
            $list = implode("', '", $unknown);
            Runner::error("Unknown $what '$list'. Use one of: " . implode(', ', $known) . '.');
        }
        return array_values(array_unique($names));
    }

    /**
     * Fails with MediaWiki's message if the status isn't OK.
     *
     * A template, not StatusValue<mixed>: StatusValue only became generic after 1.43.
     *
     * @template T of StatusValue
     * @param T $status
     */
    protected function checkStatus(StatusValue $status): void
    {
        if (!$status->isOK()) {
            Runner::error($this->statusText($status));
        }
    }

    /**
     * New content in this content model, from a file or, for -, stdin.
     */
    protected function newContent(string $model, string $file): Content
    {
        if ($file === '-' && stream_isatty(STDIN)) {
            Runner::error('The text is read from stdin. Pipe it in, or name a file.');
        }
        $text = $file === '-'
            ? stream_get_contents(STDIN)
            // Reading a directory gives '' on Linux, which would blank the page.
            : (is_dir($file) ? false : @file_get_contents($file));
        if ($text === false) {
            Runner::error("Can't read '$file'.");
        }
        return $this->services()->getContentHandlerFactory()
            ->getContentHandler($model)
            ->unserializeContent($text);
    }

    /**
     * Saves the content, or returns null if the text didn't change.
     */
    protected function saveContent(
        PageIdentity $page,
        Content $content,
        User $performer,
        string $summary,
        int $flags
    ): ?RevisionRecord {

        $updater = $this->services()->getPageUpdaterFactory()->newPageUpdater($page, $performer);
        $updater->setContent(SlotRecord::MAIN, $content);
        $revision = $updater->saveRevision(
            CommentStoreComment::newUnsavedComment($summary),
            EDIT_AUTOSUMMARY | $flags
        );
        $this->checkStatus($updater->getStatus());
        return $revision;
    }

    /**
     * Ends the command with the reason if the wiki is read-only.
     */
    protected function failIfReadOnly(): void
    {
        $readOnly = $this->services()->getReadOnlyMode();
        if ($readOnly->isReadOnly()) {
            Runner::error(self::readOnlyMessage((string) $readOnly->getReason()));
        }
    }

    /**
     * Runs a maintenance script through maintenance/run.php in a PHP process of its own, quiet
     * under --quiet. If the script fails, the command ends with the script's exit code.
     *
     * @param string[] $args The script name and its arguments.
     * @param bool $interactive Whether the script is a prompt the user types into.
     */
    protected function maintenance(array $args, bool $interactive = false): void
    {
        $path = $this->cli->wikiPath();
        // MediaWiki prefers MW_INSTALL_PATH to the script's location, so one set for another
        // wiki would win over --path.
        putenv("MW_INSTALL_PATH=$path");
        // Right after the script name, so it can't end up after a `--`.
        $quiet = Runner::quiet() ? ['--quiet'] : [];
        array_splice($args, 1, 0, $quiet);
        // The script gets mw's own stdin, stdout and stderr instead of pipes, so an interactive
        // one such as the shell sees the terminal. Ctrl-C reaches it too: in the shell it
        // interrupts running code and leaves the shell open, so mw ignores Ctrl-C meanwhile instead
        // of exiting and leaving the shell behind. Ctrl-C at the shell's prompt ends the shell.
        // Other scripts end on Ctrl-C, and mw with them.
        $trap = $interactive && function_exists('pcntl_signal');
        $previous = $trap ? pcntl_signal_get_handler(SIGINT) : 0;
        if ($trap) {
            pcntl_signal(SIGINT, static fn () => null);
        }
        $cmd = [PHP_BINARY, "$path/maintenance/run.php", ...array_values($args)];
        $pipes = [];
        $process = proc_open($cmd, [STDIN, STDOUT, STDERR], $pipes);
        $code = $process === false ? 1 : proc_close($process);
        if ($trap) {
            pcntl_signal(SIGINT, $previous);
        }
        if ($code !== 0) {
            throw new ExitException('', $code);
        }
    }

    /**
     * "The wiki is read-only: <reason>." for a read-only reason, with one final period.
     */
    protected static function readOnlyMessage(string $reason): string
    {
        $reason = trim($reason);
        $end = preg_match('/[.!?]$/', $reason) ? '' : '.';
        return $reason === '' ? 'The wiki is read-only.' : "The wiki is read-only: $reason$end";
    }

    /**
     * An --expiry value as a Unix timestamp, or 'infinity'. Fails unless it's in the future.
     */
    protected static function expiry(string $input): int|string
    {
        $expiry = in_array($input, ExpiryDef::INFINITY_VALS, true) ? 'infinity' : strtotime($input);
        if ($expiry === false || ($expiry !== 'infinity' && $expiry <= time())) {
            Runner::error(
                "Invalid expiry '$input'. Use a future time like '1 week' or 'infinite'."
            );
        }
        return $expiry;
    }

    /**
     * A count with its noun for a message: 1 page, 2 pages.
     */
    protected static function plural(int $count, string $noun): string
    {
        return "$count $noun" . ($count === 1 ? '' : 's');
    }

    /**
     * A unified diff between two texts, headed by their names. An empty text has no lines.
     */
    protected static function diff(string $oldName, string $old, string $newName, string $new): string
    {
        $lines = static fn (string $text): array => $text === '' ? [] : explode("\n", $text);
        $formatter = new class extends UnifiedDiffFormatter {
            /**
             * MediaWiki starts an empty range at the line after it, patch tools at the line before.
             */
            // phpcs:ignore Syde.Functions.ArgumentTypeDeclaration -- Signature of UnifiedDiffFormatter.
            protected function blockHeader($xbeg, $xlen, $ybeg, $ylen): string
            {
                return parent::blockHeader(
                    $xlen ? $xbeg : $xbeg - 1,
                    $xlen,
                    $ylen ? $ybeg : $ybeg - 1,
                    $ylen
                );
            }
        };
        $hunks = $formatter->format(new Diff($lines($old), $lines($new)));
        return "--- $oldName\n+++ $newName\n" . rtrim($hunks, "\n");
    }

    /**
     * Names quoted for a message: 'a', 'b', 'c'.
     *
     * @param string[] $items
     */
    protected static function quoted(array $items): string
    {
        return "'" . implode("', '", $items) . "'";
    }

    /**
     * The user name from an option such as --by, as MediaWiki stores it: a user's name, or its ID
     * if no user has that name, or an IP address (2001:DB8:0:0:0:0:0:1 for 2001:db8::1).
     */
    protected function userName(string $option, string $name): string
    {
        if ($name === '') {
            Runner::error("--$option needs a value.");
        }
        // Older names that are no longer valid only get their first letter capitalized.
        return $this->registeredUser($name)?->getName()
            ?? $this->services()->getActorStore()->normalizeUserName($name)
            ?? ($this->services()->getUserNameUtils()
                ->getCanonical($name, UserNameUtils::RIGOR_NONE) ?: $name);
    }

    /**
     * A database timestamp as 'Y-m-d H:i:s' in UTC, or null.
     */
    protected static function timestamp(?string $timestamp): ?string
    {
        // PHP reads YmdHis (MySQL, SQLite) and PostgreSQL timestamps, which may carry an offset.
        $utc = new DateTimeZone('UTC');
        return $timestamp === null ? null : (new DateTimeImmutable($timestamp, $utc))
            ->setTimezone($utc)->format('Y-m-d H:i:s');
    }

    /**
     * A namespace index from a number, a (localized) namespace name or an alias, or fails.
     */
    protected function namespace(string $input): int
    {
        // MediaWiki reads _ as a space and ignores spaces around a name.
        $name = trim(strtr($input, '_', ' '));
        $index = match (true) {
            // getNsIndex() would read '' as the main namespace.
            $name === '' => false,
            preg_match('/^-?\d+$/D', $name) === 1 => (int) $name,
            default => $this->services()->getContentLanguage()
                ->getNsIndex(strtr($name, ' ', '_')),
        };
        if ($index === false || !$this->services()->getNamespaceInfo()->exists($index)) {
            Runner::error("Unknown namespace '$input'.");
        }
        return $index;
    }

    /**
     * --limit as a number, or null without it. Fails unless it's a positive integer.
     *
     * @param array<string,string|bool> $assocArgs
     */
    protected function limit(array $assocArgs): ?int
    {
        if (!isset($assocArgs['limit'])) {
            return null;
        }
        $limit = (string) $assocArgs['limit'];
        if (!ctype_digit($limit) || (int) $limit < 1) {
            Runner::error('--limit must be a positive number.');
        }
        return (int) $limit;
    }

    /**
     * Fails unless Semantic MediaWiki 7 or later is loaded. $command names the command in the
     * error.
     */
    protected function needsSmw(string $command): void
    {
        // SMW\Query\QueryProcessor is new in SMW 7.
        $loaded = $this->services()->getExtensionRegistry()->isLoaded('SemanticMediaWiki')
            && class_exists(QueryProcessor::class);
        $loaded || Runner::error("$command needs Semantic MediaWiki 7 or later.");
    }

    /**
     * Applies --limit to the query, if given.
     *
     * @param array<string,string|bool> $assocArgs
     */
    protected function applyLimit(SelectQueryBuilder $query, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        if ($limit !== null) {
            $query->limit($limit);
        }
    }

    /**
     * A condition for titles in this DB key field that start with the prefix, written as on a page.
     */
    protected function titlePrefix(
        IReadableDatabase $db,
        string $field,
        string $prefix,
        int $namespace
    ): IExpression {

        $prefix = strtr($prefix, ' ', '_');
        if ($this->services()->getNamespaceInfo()->isCapitalized($namespace)) {
            $prefix = $this->services()->getContentLanguage()->ucfirst($prefix);
        }
        return $db->expr($field, IExpression::LIKE, new LikeValue($prefix, $db->anyString()));
    }

    /**
     * The category title for a name with or without the (localized) namespace prefix.
     */
    protected function category(string $name): Title
    {
        $factory = $this->services()->getTitleFactory();
        // A leading colon, as in [[:Category:Foo]], is allowed.
        $text = ltrim($name, ':');
        $title = $factory->newFromText($text, NS_CATEGORY);
        if ($title && $title->getNamespace() !== NS_CATEGORY) {
            // "Help:Foo" names the category Category:Help:Foo, not the help page.
            $title = $factory->makeTitleSafe(NS_CATEGORY, $text);
        }
        return $title ?? Runner::error("Invalid category '$name'.");
    }
}
