<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\ConversationOverview;
use SpeedPuzzling\Web\Results\OfferedBox;
use SpeedPuzzling\Web\Services\Messaging\OffersInChats;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\ChatOffer;
use SpeedPuzzling\Web\Value\ConversationStatus;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

readonly final class GetConversations
{
    /**
     * The last message on one line, at most 240 characters: longer than the widest row of the list, which cuts it with
     * its own "…". A text cut here ends with the same sign, so no message ever just stops.
     */
    private const string PREVIEW = <<<'SQL'
regexp_replace(btrim(regexp_replace(cm.content, '\s+', ' ', 'g')), '^(.{239}).{2,}$', '\1…')
SQL;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private PrivateProfileAccess $privateProfileAccess,
        private OffersInChats $offersInChats,
    ) {
    }

    /**
     * @return array<ConversationOverview>
     */
    public function forPlayer(string $playerId, null|ConversationStatus $status = null): array
    {
        $preview = self::PREVIEW;
        $params = ['playerId' => $playerId, 'now' => $this->clock->now()->format('Y-m-d H:i:s')];

        if ($status !== null) {
            $statusFilter = 'AND c.status = :status';
            $params['status'] = $status->value;
        } else {
            // Show accepted conversations + pending/ignored conversations where the player is the initiator
            $statusFilter = 'AND (c.status = :statusAccepted OR (c.status IN (:statusPending, :statusIgnored) AND c.initiator_id = :playerId))';
            $params['statusAccepted'] = ConversationStatus::Accepted->value;
            $params['statusPending'] = ConversationStatus::Pending->value;
            $params['statusIgnored'] = ConversationStatus::Ignored->value;
        }

        // A message to a private player who never answered is no conversation yet: they stay hidden. Not about an offer (a sold
        // one keeps its puzzle only) - its seller acts in public. Requests the player got are written by the other one: named
        $params['accepted'] = ConversationStatus::Accepted->value;
        $recipientIsHidden = $this->privateProfileAccess->sqlIsPrivate('rp');
        $recipientTookPart = HasExistingConversation::sqlTookPart('c.recipient_id', ':playerId');

        $query = <<<SQL
SELECT
    c.id AS conversation_id,
    c.status,
    c.last_message_at,
    c.sell_swap_list_item_id,
    c.box_name,
    (
        c.initiator_id = :playerId
        AND c.sell_swap_list_item_id IS NULL
        AND c.puzzle_id IS NULL
        AND {$recipientIsHidden}
        AND NOT {$recipientTookPart}
    ) AS other_player_hidden,
    -- Other participant info
    CASE WHEN c.initiator_id = :playerId THEN c.recipient_id ELSE c.initiator_id END AS other_player_id,
    CASE WHEN c.initiator_id = :playerId THEN rp.name ELSE ip.name END AS other_player_name,
    CASE WHEN c.initiator_id = :playerId THEN rp.code ELSE ip.code END AS other_player_code,
    CASE WHEN c.initiator_id = :playerId THEN rp.avatar ELSE ip.avatar END AS other_player_avatar,
    CASE WHEN c.initiator_id = :playerId THEN rp.country ELSE ip.country END AS other_player_country,
    -- Last message preview
    (
        SELECT {$preview}
        FROM chat_message cm
        WHERE cm.conversation_id = c.id
        ORDER BY cm.sent_at DESC
        LIMIT 1
    ) AS last_message_preview,
    -- Was last message sent by current player?
    (
        SELECT cm.sender_id = :playerId
        FROM chat_message cm
        WHERE cm.conversation_id = c.id
        ORDER BY cm.sent_at DESC
        LIMIT 1
    ) AS last_message_sent_by_me,
    -- System message type of last message (NULL for regular messages)
    (
        SELECT cm.system_message_type
        FROM chat_message cm
        WHERE cm.conversation_id = c.id
        ORDER BY cm.sent_at DESC
        LIMIT 1
    ) AS last_message_system_type,
    -- Unread count for this player
    (
        SELECT COUNT(*)
        FROM chat_message cm
        WHERE cm.conversation_id = c.id
            AND cm.read_at IS NULL
            AND (
                (cm.sender_id IS NOT NULL AND cm.sender_id != :playerId)
                OR cm.sender_id IS NULL
            )
    ) AS unread_count,
    -- Puzzle context
    p.id AS puzzle_id,
    p.name AS puzzle_name,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS puzzle_image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS puzzle_image_ratio,
    (p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp) AS puzzle_image_hidden,
    sli.listing_type AS listing_type,
    sli.price AS listing_price,
    COALESCE(sli.player_id = :playerId, false) AS listing_is_viewers
FROM conversation c
JOIN player ip ON c.initiator_id = ip.id
JOIN player rp ON c.recipient_id = rp.id
LEFT JOIN puzzle p ON c.puzzle_id = p.id
LEFT JOIN sell_swap_list_item sli ON c.sell_swap_list_item_id = sli.id
WHERE (c.initiator_id = :playerId OR c.recipient_id = :playerId)
    {$statusFilter}
    AND NOT EXISTS (
        SELECT 1 FROM user_block ub
        WHERE ub.blocker_id = :playerId
        AND ub.blocked_id = CASE WHEN c.initiator_id = :playerId THEN c.recipient_id ELSE c.initiator_id END
    )
ORDER BY c.last_message_at DESC NULLS LAST
SQL;

        $data = $this->database
            ->executeQuery($query, $params)
            ->fetchAllAssociative();

        [$secret, $boxes] = $this->offersOf($data, $playerId);

        return array_map(static function (array $row) use ($secret, $boxes): ConversationOverview {
            /** @var array{
             *     conversation_id: string,
             *     status: string,
             *     last_message_at: null|string,
             *     sell_swap_list_item_id: null|string,
             *     box_name: null|string,
             *     other_player_hidden: bool,
             *     other_player_id: string,
             *     other_player_name: null|string,
             *     other_player_code: string,
             *     other_player_avatar: null|string,
             *     other_player_country: null|string,
             *     last_message_preview: null|string,
             *     last_message_sent_by_me: null|bool,
             *     last_message_system_type: null|string,
             *     unread_count: int|string,
             *     puzzle_id: null|string,
             *     puzzle_name: null|string,
             *     puzzle_image: null|string,
             *     puzzle_image_ratio: null|string,
             *     puzzle_image_hidden: bool,
             *     listing_type: null|string,
             *     listing_price: null|string,
             * } $row
             */

            $isSecret = isset($secret[$row['conversation_id']]);
            $box = $isSecret ? null : $boxes[$row['conversation_id']] ?? null;
            // Of a box nothing of its first puzzle: it can be the one that is kept secret
            $isPuzzleShown = $isSecret === false && $box === null;

            return new ConversationOverview(
                conversationId: $row['conversation_id'],
                otherPlayerName: $row['other_player_hidden'] ? PlayerDisplayName::code($row['other_player_code']) : PlayerDisplayName::of($row['other_player_name'], $row['other_player_code']),
                otherPlayerCode: $row['other_player_code'],
                otherPlayerId: $row['other_player_id'],
                otherPlayerAvatar: $row['other_player_hidden'] ? null : $row['other_player_avatar'],
                otherPlayerCountry: $row['other_player_hidden'] ? null : $row['other_player_country'],
                lastMessagePreview: $row['last_message_preview'],
                lastMessageAt: $row['last_message_at'] !== null ? new DateTimeImmutable($row['last_message_at']) : null,
                unreadCount: (int) $row['unread_count'],
                status: ConversationStatus::from($row['status']),
                puzzleName: $isSecret ? null : $box->name ?? $row['puzzle_name'],
                puzzleId: $isPuzzleShown ? $row['puzzle_id'] : null,
                sellSwapListItemId: $row['sell_swap_list_item_id'],
                puzzleImage: $isPuzzleShown ? $row['puzzle_image'] : null,
                puzzleImageRatio: $isPuzzleShown && $row['puzzle_image_ratio'] !== null ? (float) $row['puzzle_image_ratio'] : null,
                puzzleImageHidden: $box === null && $row['puzzle_image_hidden'],
                isPuzzleSecret: $isSecret,
                box: $box,
                isAboutBox: $row['box_name'] !== null,
                listingType: $row['listing_type'],
                listingPrice: $row['listing_price'] !== null ? (float) $row['listing_price'] : null,
                lastMessageSentByMe: (bool) ($row['last_message_sent_by_me'] ?? false),
                lastMessageSystemType: $row['last_message_system_type'],
                isOtherPlayerHidden: $row['other_player_hidden'],
            );
        }, $data);
    }

    /**
     * @return array<ConversationOverview>
     */
    public function pendingRequestsForPlayer(string $playerId): array
    {
        $query = <<<SQL
SELECT
    c.id AS conversation_id,
    c.status,
    c.last_message_at,
    c.created_at,
    c.sell_swap_list_item_id,
    c.box_name,
    c.initiator_id AS other_player_id,
    ip.name AS other_player_name,
    ip.code AS other_player_code,
    ip.avatar AS other_player_avatar,
    ip.country AS other_player_country,
    p.id AS puzzle_id,
    p.name AS puzzle_name,
    p.pieces_count AS puzzle_pieces_count,
    pm.name AS puzzle_brand,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS puzzle_image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS puzzle_image_ratio,
    (p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp) AS puzzle_image_hidden,
    sli.listing_type AS listing_type,
    sli.price AS listing_price,
    COALESCE(sli.player_id = :playerId, false) AS listing_is_viewers,
    COALESCE(seller.sell_swap_list_settings->>'custom_currency', NULLIF(seller.sell_swap_list_settings->>'currency', 'custom')) AS listing_currency
FROM conversation c
JOIN player ip ON c.initiator_id = ip.id
LEFT JOIN puzzle p ON c.puzzle_id = p.id
LEFT JOIN manufacturer pm ON pm.id = p.manufacturer_id
LEFT JOIN sell_swap_list_item sli ON c.sell_swap_list_item_id = sli.id
LEFT JOIN player seller ON sli.player_id = seller.id
WHERE c.recipient_id = :playerId
    AND c.status = :status
    AND NOT EXISTS (
        SELECT 1 FROM user_block ub
        WHERE ub.blocker_id = :playerId
        AND ub.blocked_id = c.initiator_id
    )
ORDER BY c.created_at DESC
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'playerId' => $playerId,
                'status' => ConversationStatus::Pending->value,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        [$secret, $boxes] = $this->offersOf($data, $playerId);

        return array_map(static function (array $row) use ($secret, $boxes): ConversationOverview {
            /** @var array{
             *     conversation_id: string,
             *     status: string,
             *     last_message_at: null|string,
             *     created_at: string,
             *     sell_swap_list_item_id: null|string,
             *     box_name: null|string,
             *     other_player_id: string,
             *     other_player_name: null|string,
             *     other_player_code: string,
             *     other_player_avatar: null|string,
             *     other_player_country: null|string,
             *     puzzle_id: null|string,
             *     puzzle_name: null|string,
             *     puzzle_pieces_count: null|int,
             *     puzzle_brand: null|string,
             *     puzzle_image: null|string,
             *     puzzle_image_ratio: null|string,
             *     puzzle_image_hidden: bool,
             *     listing_type: null|string,
             *     listing_price: null|string,
             *     listing_currency: null|string,
             * } $row
             */

            $isSecret = isset($secret[$row['conversation_id']]);
            $box = $isSecret ? null : $boxes[$row['conversation_id']] ?? null;
            // Of a box nothing of its first puzzle: it can be the one that is kept secret
            $isPuzzleShown = $isSecret === false && $box === null;

            return new ConversationOverview(
                conversationId: $row['conversation_id'],
                otherPlayerName: PlayerDisplayName::of($row['other_player_name'], $row['other_player_code']),
                otherPlayerCode: $row['other_player_code'],
                otherPlayerId: $row['other_player_id'],
                otherPlayerAvatar: $row['other_player_avatar'],
                otherPlayerCountry: $row['other_player_country'],
                lastMessagePreview: null,
                lastMessageAt: $row['last_message_at'] !== null ? new DateTimeImmutable($row['last_message_at']) : new DateTimeImmutable($row['created_at']),
                unreadCount: 0,
                status: ConversationStatus::from($row['status']),
                puzzleName: $isSecret ? null : $box->name ?? $row['puzzle_name'],
                puzzleId: $isPuzzleShown ? $row['puzzle_id'] : null,
                puzzlePiecesCount: $isPuzzleShown ? $row['puzzle_pieces_count'] : null,
                puzzleBrand: $isPuzzleShown ? $row['puzzle_brand'] : null,
                sellSwapListItemId: $row['sell_swap_list_item_id'],
                puzzleImage: $isPuzzleShown ? $row['puzzle_image'] : null,
                puzzleImageRatio: $isPuzzleShown && $row['puzzle_image_ratio'] !== null ? (float) $row['puzzle_image_ratio'] : null,
                puzzleImageHidden: $box === null && $row['puzzle_image_hidden'],
                isPuzzleSecret: $isSecret,
                box: $box,
                isAboutBox: $row['box_name'] !== null,
                listingType: $row['listing_type'],
                listingPrice: $row['listing_price'] !== null ? (float) $row['listing_price'] : null,
                listingCurrency: $row['listing_currency'],
            );
        }, $data);
    }

    /**
     * @return array<ConversationOverview>
     */
    public function ignoredForPlayer(string $playerId): array
    {
        $preview = self::PREVIEW;
        $query = <<<SQL
SELECT
    c.id AS conversation_id,
    c.status,
    c.last_message_at,
    c.created_at,
    c.sell_swap_list_item_id,
    c.box_name,
    c.initiator_id AS other_player_id,
    ip.name AS other_player_name,
    ip.code AS other_player_code,
    ip.avatar AS other_player_avatar,
    ip.country AS other_player_country,
    (
        SELECT {$preview}
        FROM chat_message cm
        WHERE cm.conversation_id = c.id
        ORDER BY cm.sent_at DESC
        LIMIT 1
    ) AS last_message_preview,
    (
        SELECT cm.sender_id = :playerId
        FROM chat_message cm
        WHERE cm.conversation_id = c.id
        ORDER BY cm.sent_at DESC
        LIMIT 1
    ) AS last_message_sent_by_me,
    (
        SELECT cm.system_message_type
        FROM chat_message cm
        WHERE cm.conversation_id = c.id
        ORDER BY cm.sent_at DESC
        LIMIT 1
    ) AS last_message_system_type,
    p.id AS puzzle_id,
    p.name AS puzzle_name,
    p.pieces_count AS puzzle_pieces_count,
    pm.name AS puzzle_brand,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS puzzle_image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS puzzle_image_ratio,
    (p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp) AS puzzle_image_hidden,
    sli.listing_type AS listing_type,
    sli.price AS listing_price,
    COALESCE(sli.player_id = :playerId, false) AS listing_is_viewers,
    COALESCE(seller.sell_swap_list_settings->>'custom_currency', NULLIF(seller.sell_swap_list_settings->>'currency', 'custom')) AS listing_currency
FROM conversation c
JOIN player ip ON c.initiator_id = ip.id
LEFT JOIN puzzle p ON c.puzzle_id = p.id
LEFT JOIN manufacturer pm ON pm.id = p.manufacturer_id
LEFT JOIN sell_swap_list_item sli ON c.sell_swap_list_item_id = sli.id
LEFT JOIN player seller ON sli.player_id = seller.id
WHERE c.recipient_id = :playerId
    AND c.status = :status
    AND NOT EXISTS (
        SELECT 1 FROM user_block ub
        WHERE ub.blocker_id = :playerId
        AND ub.blocked_id = c.initiator_id
    )
ORDER BY c.last_message_at DESC NULLS LAST, c.created_at DESC
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'playerId' => $playerId,
                'status' => ConversationStatus::Ignored->value,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        [$secret, $boxes] = $this->offersOf($data, $playerId);

        return array_map(static function (array $row) use ($secret, $boxes): ConversationOverview {
            /** @var array{
             *     conversation_id: string,
             *     status: string,
             *     last_message_at: null|string,
             *     created_at: string,
             *     sell_swap_list_item_id: null|string,
             *     box_name: null|string,
             *     other_player_id: string,
             *     other_player_name: null|string,
             *     other_player_code: string,
             *     other_player_avatar: null|string,
             *     other_player_country: null|string,
             *     last_message_preview: null|string,
             *     last_message_sent_by_me: null|bool,
             *     last_message_system_type: null|string,
             *     puzzle_id: null|string,
             *     puzzle_name: null|string,
             *     puzzle_pieces_count: null|int,
             *     puzzle_brand: null|string,
             *     puzzle_image: null|string,
             *     puzzle_image_ratio: null|string,
             *     puzzle_image_hidden: bool,
             *     listing_type: null|string,
             *     listing_price: null|string,
             *     listing_currency: null|string,
             * } $row
             */

            $isSecret = isset($secret[$row['conversation_id']]);
            $box = $isSecret ? null : $boxes[$row['conversation_id']] ?? null;
            // Of a box nothing of its first puzzle: it can be the one that is kept secret
            $isPuzzleShown = $isSecret === false && $box === null;

            return new ConversationOverview(
                conversationId: $row['conversation_id'],
                otherPlayerName: PlayerDisplayName::of($row['other_player_name'], $row['other_player_code']),
                otherPlayerCode: $row['other_player_code'],
                otherPlayerId: $row['other_player_id'],
                otherPlayerAvatar: $row['other_player_avatar'],
                otherPlayerCountry: $row['other_player_country'],
                lastMessagePreview: $row['last_message_preview'],
                lastMessageAt: $row['last_message_at'] !== null ? new DateTimeImmutable($row['last_message_at']) : new DateTimeImmutable($row['created_at']),
                unreadCount: 0,
                status: ConversationStatus::from($row['status']),
                puzzleName: $isSecret ? null : $box->name ?? $row['puzzle_name'],
                puzzleId: $isPuzzleShown ? $row['puzzle_id'] : null,
                puzzlePiecesCount: $isPuzzleShown ? $row['puzzle_pieces_count'] : null,
                puzzleBrand: $isPuzzleShown ? $row['puzzle_brand'] : null,
                sellSwapListItemId: $row['sell_swap_list_item_id'],
                puzzleImage: $isPuzzleShown ? $row['puzzle_image'] : null,
                puzzleImageRatio: $isPuzzleShown && $row['puzzle_image_ratio'] !== null ? (float) $row['puzzle_image_ratio'] : null,
                puzzleImageHidden: $box === null && $row['puzzle_image_hidden'],
                isPuzzleSecret: $isSecret,
                box: $box,
                isAboutBox: $row['box_name'] !== null,
                listingType: $row['listing_type'],
                listingPrice: $row['listing_price'] !== null ? (float) $row['listing_price'] : null,
                listingCurrency: $row['listing_currency'],
                lastMessageSentByMe: (bool) ($row['last_message_sent_by_me'] ?? false),
                lastMessageSystemType: $row['last_message_system_type'],
            );
        }, $data);
    }

    /**
     * What the conversations are about: those a round has hidden since from this player (as on the marketplace, a listing's
     * seller still reads which one it is), and the whole boxes. One statement for the whole list, two more with a box in it.
     *
     * @param array<array<string, mixed>> $rows
     * @return array{0: array<array-key, true>, 1: array<array-key, OfferedBox>} by conversation id
     */
    private function offersOf(array $rows, string $playerId): array
    {
        $offers = [];

        foreach ($rows as $row) {
            /** @var array{conversation_id: string, sell_swap_list_item_id: null|string, puzzle_id: null|string, box_name: null|string, listing_is_viewers: bool} $row */
            $offers[$row['conversation_id']] = new ChatOffer($row['sell_swap_list_item_id'], $row['puzzle_id'], $row['box_name'], $row['listing_is_viewers']);
        }

        return [$this->offersInChats->secretAmong($offers, $playerId), $this->offersInChats->boxesAmong($offers)];
    }

    /**
     * The Messages count of the web header and the apps' top bar (docs/features/mobile-apps/native-chrome.md "Top bar"):
     * accepted conversations with an unread message + message requests waiting for this player's answer (Jan
     * 2026-12-03). Neither counts a player this player blocked - the same rule as the conversation and request lists.
     */
    public function countUnreadForPlayer(string $playerId): int
    {
        $query = <<<SQL
SELECT
    (
        SELECT COUNT(DISTINCT c.id)
        FROM conversation c
        JOIN chat_message cm ON cm.conversation_id = c.id
        WHERE (c.initiator_id = :playerId OR c.recipient_id = :playerId)
            AND c.status = :accepted
            AND cm.read_at IS NULL
            AND (
                (cm.sender_id IS NOT NULL AND cm.sender_id != :playerId)
                OR cm.sender_id IS NULL
            )
            AND NOT EXISTS (
                SELECT 1 FROM user_block ub
                WHERE ub.blocker_id = :playerId
                AND ub.blocked_id = CASE WHEN c.initiator_id = :playerId THEN c.recipient_id ELSE c.initiator_id END
            )
    ) + (
        SELECT COUNT(*)
        FROM conversation c
        WHERE c.recipient_id = :playerId
            AND c.status = :pending
            AND NOT EXISTS (
                SELECT 1 FROM user_block ub
                WHERE ub.blocker_id = :playerId
                AND ub.blocked_id = c.initiator_id
            )
    )
SQL;

        $result = $this->database
            ->executeQuery($query, [
                'playerId' => $playerId,
                'accepted' => ConversationStatus::Accepted->value,
                'pending' => ConversationStatus::Pending->value,
            ])
            ->fetchOne();

        return is_numeric($result) ? (int) $result : 0;
    }
}
