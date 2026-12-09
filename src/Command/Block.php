<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\Block\DatabaseBlock;
use MwCli\Command;
use MwCli\Formatter;
use MwCli\Runner;
use stdClass;
use Wikimedia\IPUtils;

/**
 * Blocks and unblocks users and IP addresses, and lists the blocks.
 */
class Block extends Command
{
    /**
     * Blocks a user, an IP address or an IP range from editing.
     *
     * As on Special:Block by default, the block also stops the target from creating accounts and
     * blocks the IP addresses a blocked user edits from. A block of an IP address or range doesn't
     * stop logged-in users.
     *
     * ## OPTIONS
     *
     * <target>
     * : User name, IP address or IP range, e.g. 192.0.2.0/24.
     *
     * [--expiry=<expiry>]
     * : When the block ends, e.g. '1 week', '2030-01-01' or infinite. Default: infinite.
     *
     * [--reason=<reason>]
     * : Reason, shown in the block log.
     *
     * ## EXAMPLES
     *
     *     mw block create Spammer --reason='Spam'
     *     mw block create 192.0.2.1 --expiry='3 days'
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function create(array $args, array $assocArgs): void
    {
        $target = $this->target($args[0], false);
        $expiry = self::expiry((string) ($assocArgs['expiry'] ?? 'infinity'));
        $this->failIfReadOnly();
        $status = $this->services()->getBlockUserFactory()->newBlockUser(
            $target,
            $this->performer(),
            // The checked time, so that a relative one such as '1 week' isn't read again.
            is_int($expiry) ? gmdate('Y-m-d\TH:i:s\Z', $expiry) : $expiry,
            (string) ($assocArgs['reason'] ?? ''),
            // Special:Block's defaults where BlockUser's differ.
            ['isCreateAccountBlocked' => true, 'isHardBlock' => false]
        )->placeBlockUnsafe();
        $this->checkStatus($status);
        /** @var DatabaseBlock $block */
        $block = $status->getValue();
        $text = self::expiryText($block->getExpiry());
        $until = $text === 'infinity' ? 'indefinitely' : "until $text";
        Runner::success("Blocked '{$block->getTargetName()}' $until (block {$block->getId()}).");
    }

    /**
     * Removes the block of a user, an IP address or an IP range.
     *
     * ## OPTIONS
     *
     * <target>
     * : User name, IP address or IP range, or the block ID as #<id>.
     *
     * [--reason=<reason>]
     * : Reason, shown in the block log.
     *
     * [--yes]
     * : Don't ask for confirmation.
     *
     * ## EXAMPLES
     *
     *     mw block delete Spammer --reason='Appeal accepted' --yes
     *     mw block delete '#12'
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function delete(array $args, array $assocArgs): void
    {
        $target = $this->target($args[0], true);
        // For an IP address, this also finds the block of a range that covers it.
        $block = $this->services()->getDatabaseBlockStore()->newFromTarget($target, $target, true);
        $auto = $block?->getType() === DatabaseBlock::TYPE_AUTO;
        // Only its ID removes an autoblock.
        if (!$block || $block->isExpired() || ($auto && $target[0] !== '#')) {
            Runner::error("'$target' isn't blocked.");
        }
        $address = IPUtils::isValid($target) || IPUtils::isValidRange($target);
        if (!$auto && $address && $block->getTargetName() !== IPUtils::sanitizeRange($target)) {
            $range = $block->getTargetName();
            Runner::error("'$target' isn't blocked itself, only as part of '$range'.");
        }
        // MediaWiki shows neither the IP address of an autoblock nor a hidden user's name.
        $name = $auto || $block->getHideName() ? "#{$block->getId()}" : $block->getTargetName();
        $this->failIfReadOnly();
        Runner::confirm("Unblock '$name'?", $assocArgs);
        // By ID, so that it's the block that was confirmed.
        $this->checkStatus($this->services()->getUnblockUserFactory()->newUnblockUser(
            "#{$block->getId()}",
            $this->performer(),
            (string) ($assocArgs['reason'] ?? '')
        )->unblockUnsafe());
        Runner::success("Unblocked '$name'.");
    }

    /**
     * Lists the active blocks, newest first.
     *
     * Leaves out autoblocks, which MediaWiki places on the IP addresses of blocked users, and
     * blocks whose target is hidden.
     *
     * ## OPTIONS
     *
     * [--limit=<n>]
     * : List at most this many blocks.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: id, target, by, timestamp, expiry, reason, sitewide.
     * Default: id, target, expiry, reason.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw block list
     *     mw block list --format=json --fields=target,by,timestamp
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $dbr = $this->services()->getConnectionProvider()->getReplicaDatabase();
        $query = $dbr->newSelectQueryBuilder()
            ->select([
                'bl_id', 'bt_address', 'bt_user_text', 'bl_timestamp', 'bl_expiry', 'bl_sitewide',
                'actor_name', 'comment_text',
            ])
            ->from('block')
            ->join('block_target', null, 'bt_id = bl_target')
            ->join('actor', null, 'actor_id = bl_by_actor')
            ->join('comment', null, 'comment_id = bl_reason_id')
            ->where([
                'bt_auto' => 0,
                'bl_expiry > ' . $dbr->addQuotes($dbr->timestamp()),
                // A user is hidden if any of their blocks hides them.
                $this->services()->getHideUserUtils()->getExpression($dbr, 'block_target.bt_user'),
            ])
            ->orderBy(['bl_timestamp', 'bl_id'], 'DESC')
            ->caller(__METHOD__);
        $this->applyLimit($query, $assocArgs);
        $rows = [];
        foreach ($query->fetchResultSet() as $row) {
            /** @var stdClass $row */
            $rows[] = [
                'id' => (int) $row->bl_id,
                'target' => $row->bt_address ?? $row->bt_user_text,
                'by' => $row->actor_name,
                'timestamp' => self::timestamp($row->bl_timestamp),
                'expiry' => self::expiryText($dbr->decodeExpiry($row->bl_expiry)),
                'reason' => $row->comment_text,
                'sitewide' => (bool) $row->bl_sitewide,
            ];
        }
        Formatter::items($rows, $assocArgs, ['id', 'target', 'expiry', 'reason']);
    }

    /**
     * An expiry as 'Y-m-d H:i:s' in UTC, or infinity.
     */
    private static function expiryText(string $expiry): string
    {
        return $expiry === 'infinity' ? $expiry : (string) self::timestamp($expiry);
    }

    /**
     * The target if it's an IP address or range, a user name, or with $id a block ID as #<id>,
     * or fails. On other targets, MediaWiki fails with a PHP error: when blocking since 1.44, when
     * unblocking since 1.46.
     */
    private function target(string $target, bool $id): string
    {
        if (
            !IPUtils::isValid($target)
            && !IPUtils::isValidRange($target)
            && !($id && preg_match('/^#\d+$/', $target))
            && $this->services()->getUserNameUtils()->getCanonical($target) === false
        ) {
            Runner::error("Invalid user name or IP address '$target'.");
        }
        return $target;
    }
}
