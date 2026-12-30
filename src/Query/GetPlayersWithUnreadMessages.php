<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\PendingRequestNotification;
use SpeedPuzzling\Web\Results\UnreadMessageNotification;
use SpeedPuzzling\Web\Results\UnreadMessageSummary;
use SpeedPuzzling\Web\Services\Messaging\OffersInChats;
use SpeedPuzzling\Web\Value\ChatOffer;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

readonly final class GetPlayersWithUnreadMessages
{
    private const string FREQUENCY_INTERVAL_CASE = <<<SQL
    CASE p.email_notification_frequency
        WHEN '6_hours' THEN INTERVAL '6 hours'
        WHEN '12_hours' THEN INTERVAL '12 hours'
        WHEN '24_hours' THEN INTERVAL '24 hours'
        WHEN '48_hours' THEN INTERVAL '48 hours'
        WHEN '1_week' THEN INTERVAL '7 days'
        ELSE INTERVAL '24 hours'
    END
SQL;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private OffersInChats $offersInChats,
    ) {
    }

    /**
     * @return UnreadMessageNotification[]
     */
    public function findPlayersToNotify(int $limit): array
    {
        $frequencyInterval = self::FREQUENCY_INTERVAL_CASE;

        $query = <<<SQL
SELECT
    p.id as player_id,
    ua.email as player_email,
    p.name as player_name,
    p.locale as player_locale,
    MIN(cm.sent_at) as oldest_unread_at,
    COUNT(cm.id) as unread_count
FROM player p
JOIN user_account ua ON ua.user_id = p.user_id
JOIN conversation c ON (c.initiator_id = p.id OR c.recipient_id = p.id)
JOIN chat_message cm ON cm.conversation_id = c.id
WHERE p.email_notifications_enabled = true
  AND c.status = 'accepted'
  AND cm.sender_id != p.id
  AND cm.read_at IS NULL
  AND cm.sent_at < :now::timestamp - {$frequencyInterval}
  AND NOT EXISTS (
      SELECT 1 FROM user_block ub
      WHERE ub.blocker_id = p.id
      AND ub.blocked_id = CASE WHEN c.initiator_id = p.id THEN c.recipient_id ELSE c.initiator_id END
  )
  AND NOT EXISTS (
      SELECT 1 FROM digest_email_log del
      WHERE del.player_id = p.id
      AND del.sent_at > :now::timestamp - {$frequencyInterval}
  )
GROUP BY p.id, ua.email, p.name, p.locale
HAVING MIN(cm.sent_at) > COALESCE(
    (SELECT MAX(del.oldest_unread_message_at)
     FROM digest_email_log del
     WHERE del.player_id = p.id),
    '1970-01-01'::timestamptz
)
LIMIT {$limit}
SQL;

        $rows = $this->database
            ->executeQuery($query, [
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        return array_map(static function (array $row): UnreadMessageNotification {
            /** @var array{
             *     player_id: string,
             *     player_email: string,
             *     player_name: null|string,
             *     player_locale: null|string,
             *     oldest_unread_at: string,
             *     unread_count: int|string,
             * } $row
             */

            return new UnreadMessageNotification(
                playerId: $row['player_id'],
                playerEmail: $row['player_email'],
                playerName: $row['player_name'],
                playerLocale: $row['player_locale'],
                oldestUnreadAt: new DateTimeImmutable($row['oldest_unread_at']),
                totalUnreadCount: (int) $row['unread_count'],
            );
        }, $rows);
    }

    /**
     * @return PendingRequestNotification[]
     */
    public function findPlayersWithPendingRequestsToNotify(int $limit): array
    {
        $frequencyInterval = self::FREQUENCY_INTERVAL_CASE;

        $query = <<<SQL
SELECT
    p.id as player_id,
    ua.email as player_email,
    p.name as player_name,
    p.locale as player_locale,
    MIN(c.created_at) as oldest_pending_at,
    COUNT(c.id) as pending_count
FROM player p
JOIN user_account ua ON ua.user_id = p.user_id
JOIN conversation c ON c.recipient_id = p.id
WHERE p.email_notifications_enabled = true
  AND c.status = 'pending'
  AND c.created_at < :now::timestamp - {$frequencyInterval}
  AND NOT EXISTS (
      SELECT 1 FROM user_block ub
      WHERE ub.blocker_id = p.id
      AND ub.blocked_id = c.initiator_id
  )
  AND NOT EXISTS (
      SELECT 1 FROM digest_email_log del
      WHERE del.player_id = p.id
      AND del.sent_at > :now::timestamp - {$frequencyInterval}
  )
GROUP BY p.id, ua.email, p.name, p.locale
HAVING MIN(c.created_at) > COALESCE(
    (SELECT MAX(del.oldest_pending_request_at)
     FROM digest_email_log del
     WHERE del.player_id = p.id),
    '1970-01-01'::timestamptz
)
LIMIT {$limit}
SQL;

        $rows = $this->database
            ->executeQuery($query, [
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        return array_map(static function (array $row): PendingRequestNotification {
            /** @var array{
             *     player_id: string,
             *     player_email: string,
             *     player_name: null|string,
             *     player_locale: null|string,
             *     oldest_pending_at: string,
             *     pending_count: int|string,
             * } $row
             */

            return new PendingRequestNotification(
                playerId: $row['player_id'],
                playerEmail: $row['player_email'],
                playerName: $row['player_name'],
                playerLocale: $row['player_locale'],
                oldestPendingAt: new DateTimeImmutable($row['oldest_pending_at']),
                pendingCount: (int) $row['pending_count'],
            );
        }, $rows);
    }

    /**
     * @return UnreadMessageSummary[]
     */
    public function getUnreadSummaryForPlayer(string $playerId): array
    {
        $query = <<<SQL
SELECT
    sender.name as sender_name,
    sender.code as sender_code,
    COUNT(cm.id) as unread_count,
    pz.id as puzzle_id,
    pz.name as puzzle_name,
    c.sell_swap_list_item_id as listing_id,
    c.box_name,
    COALESCE(sli.player_id = :playerId, false) as listing_is_players,
    c.id as conversation_id
FROM chat_message cm
JOIN conversation c ON c.id = cm.conversation_id
JOIN player sender ON sender.id = cm.sender_id
LEFT JOIN puzzle pz ON pz.id = c.puzzle_id
LEFT JOIN sell_swap_list_item sli ON sli.id = c.sell_swap_list_item_id
WHERE (c.initiator_id = :playerId OR c.recipient_id = :playerId)
  AND c.status = 'accepted'
  AND cm.sender_id != :playerId
  AND cm.read_at IS NULL
  AND NOT EXISTS (
      SELECT 1 FROM user_block ub
      WHERE ub.blocker_id = :playerId
      AND ub.blocked_id = cm.sender_id
  )
GROUP BY sender.name, sender.code, pz.id, sli.player_id, c.id
ORDER BY MIN(cm.sent_at) ASC
SQL;

        $rows = $this->database
            ->executeQuery($query, [
                'playerId' => $playerId,
            ])
            ->fetchAllAssociative();

        // A puzzle a round has hidden since is not named to whoever may not see it; a listing's seller still reads theirs
        $offers = array_map(static function (array $row): ChatOffer {
            /** @var array{listing_id: null|string, puzzle_id: null|string, box_name: null|string, listing_is_players: bool} $row */
            return new ChatOffer($row['listing_id'], $row['puzzle_id'], $row['box_name'], $row['listing_is_players']);
        }, array_column($rows, null, 'conversation_id'));
        $secret = $this->offersInChats->secretAmong($offers, $playerId);

        return array_map(static function (array $row) use ($secret): UnreadMessageSummary {
            /** @var array{
             *     sender_name: null|string,
             *     sender_code: string,
             *     unread_count: int|string,
             *     puzzle_id: null|string,
             *     puzzle_name: null|string,
             *     box_name: null|string,
             *     listing_is_players: bool,
             *     conversation_id: string,
             * } $row
             */

            return new UnreadMessageSummary(
                senderName: PlayerDisplayName::of($row['sender_name'], $row['sender_code']),
                senderCode: $row['sender_code'],
                unreadCount: (int) $row['unread_count'],
                puzzleName: isset($secret[$row['conversation_id']]) ? null : $row['box_name'] ?? $row['puzzle_name'],
                conversationId: $row['conversation_id'],
            );
        }, $rows);
    }

    public function countPendingRequestsForPlayer(string $playerId): int
    {
        $query = <<<SQL
SELECT COUNT(c.id)
FROM conversation c
WHERE c.recipient_id = :playerId
  AND c.status = 'pending'
  AND NOT EXISTS (
      SELECT 1 FROM user_block ub
      WHERE ub.blocker_id = :playerId
      AND ub.blocked_id = c.initiator_id
  )
SQL;

        $count = $this->database
            ->executeQuery($query, ['playerId' => $playerId])
            ->fetchOne();
        assert(is_int($count));

        return $count;
    }

    public function getOldestUnreadMessageAtForPlayer(string $playerId): null|DateTimeImmutable
    {
        $query = <<<SQL
SELECT MIN(cm.sent_at)
FROM chat_message cm
JOIN conversation c ON c.id = cm.conversation_id
WHERE (c.initiator_id = :playerId OR c.recipient_id = :playerId)
  AND c.status = 'accepted'
  AND cm.sender_id != :playerId
  AND cm.read_at IS NULL
SQL;

        $result = $this->database
            ->executeQuery($query, ['playerId' => $playerId])
            ->fetchOne();

        if (!is_string($result)) {
            return null;
        }

        return new DateTimeImmutable($result);
    }

    public function getOldestPendingRequestAtForPlayer(string $playerId): null|DateTimeImmutable
    {
        $query = <<<SQL
SELECT MIN(c.created_at)
FROM conversation c
WHERE c.recipient_id = :playerId
  AND c.status = 'pending'
SQL;

        $result = $this->database
            ->executeQuery($query, ['playerId' => $playerId])
            ->fetchOne();

        if (!is_string($result)) {
            return null;
        }

        return new DateTimeImmutable($result);
    }
}
