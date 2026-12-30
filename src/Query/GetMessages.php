<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\ChatPuzzle;
use SpeedPuzzling\Web\Results\MessagesPage;
use SpeedPuzzling\Web\Results\MessageView;
use SpeedPuzzling\Web\Results\OfferedBox;
use SpeedPuzzling\Web\Services\Messaging\OffersInChats;
use SpeedPuzzling\Web\Value\ChatOffer;
use SpeedPuzzling\Web\Value\SystemMessageType;

readonly final class GetMessages
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private OffersInChats $offersInChats,
    ) {
    }

    /**
     * Returns the newest $limit messages of the conversation in chronological (ascending) order.
     * When $beforeMessageId is given, returns the newest $limit messages older than that message
     * (cursor for loading conversation history backwards).
     */
    public function forConversation(
        string $conversationId,
        string $viewerId,
        int $limit = 50,
        null|string $beforeMessageId = null,
    ): MessagesPage {
        $cursorFilter = '';
        $params = [
            'conversationId' => $conversationId,
            'viewerId' => $viewerId,
            // One extra row to detect whether older messages exist
            'limitPlusOne' => $limit + 1,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ];

        if ($beforeMessageId !== null) {
            $cursorFilter = <<<SQL
AND (cm.sent_at, cm.id) < (
    SELECT bm.sent_at, bm.id
    FROM chat_message bm
    WHERE bm.id = :beforeMessageId AND bm.conversation_id = :conversationId
)
SQL;
            $params['beforeMessageId'] = $beforeMessageId;
        }

        $query = <<<SQL
SELECT * FROM (
    SELECT
        cm.id AS message_id,
        cm.sender_id,
        p.name AS sender_name,
        p.code AS sender_code,
        p.avatar AS sender_avatar,
        p.country AS sender_country,
        cm.content,
        cm.sent_at,
        cm.read_at,
        cm.system_message_type,
        cm.system_message_target_player_id,
        c.box_name,
        c.sell_swap_list_item_id AS listing_id,
        puzzle.id AS puzzle_id,
        (puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp) AS puzzle_image_hidden,
        puzzle.name AS puzzle_name,
        puzzle.pieces_count AS puzzle_pieces_count,
        puzzle.image AS puzzle_image,
        puzzle.image_ratio AS puzzle_image_ratio,
        manufacturer.name AS puzzle_brand,
        listing.listing_type,
        listing.price AS listing_price,
        COALESCE(seller.sell_swap_list_settings->>'custom_currency', NULLIF(seller.sell_swap_list_settings->>'currency', 'custom')) AS listing_currency,
        CASE WHEN c.initiator_id = :viewerId THEN c.recipient_id ELSE c.initiator_id END AS other_participant_id
    FROM chat_message cm
    LEFT JOIN player p ON cm.sender_id = p.id
    JOIN conversation c ON cm.conversation_id = c.id
    -- Only a line from the site is about the puzzle; a secret one (Puzzle::isHiddenAt()) is not named to anybody
    LEFT JOIN puzzle ON puzzle.id = c.puzzle_id AND cm.system_message_type IS NOT NULL
        AND (puzzle.hide_until IS NULL OR puzzle.hide_until <= :now::timestamp)
    LEFT JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
    LEFT JOIN sell_swap_list_item listing ON listing.id = c.sell_swap_list_item_id AND puzzle.id IS NOT NULL
    LEFT JOIN player seller ON seller.id = listing.player_id
    WHERE cm.conversation_id = :conversationId
    {$cursorFilter}
    ORDER BY cm.sent_at DESC, cm.id DESC
    LIMIT :limitPlusOne
) newest
ORDER BY newest.sent_at ASC, newest.message_id ASC
SQL;

        $data = $this->database
            ->executeQuery($query, $params)
            ->fetchAllAssociative();

        $hasOlderMessages = count($data) > $limit;

        if ($hasOlderMessages) {
            // The extra row is the oldest one - first in ascending order
            $data = array_slice($data, 1);
        }

        $box = $this->boxOf($data);

        $messages = array_map(static function (array $row) use ($viewerId, $box): MessageView {
            /** @var array{
             *     message_id: string,
             *     sender_id: null|string,
             *     sender_name: null|string,
             *     sender_code: null|string,
             *     sender_avatar: null|string,
             *     sender_country: null|string,
             *     content: string,
             *     sent_at: string,
             *     read_at: null|string,
             *     system_message_type: null|string,
             *     system_message_target_player_id: null|string,
             *     box_name: null|string,
             *     listing_id: null|string,
             *     puzzle_id: null|string,
             *     puzzle_image_hidden: null|bool,
             *     puzzle_name: null|string,
             *     puzzle_pieces_count: null|int,
             *     puzzle_image: null|string,
             *     puzzle_image_ratio: null|float|string,
             *     puzzle_brand: null|string,
             *     listing_type: null|string,
             *     listing_price: null|float|string,
             *     listing_currency: null|string,
             *     other_participant_id: null|string,
             * } $row
             */

            $isSystemMessage = $row['system_message_type'] !== null;
            $systemTranslationKey = null;

            if ($isSystemMessage && $row['system_message_type'] !== null) {
                $type = SystemMessageType::from($row['system_message_type']);
                $systemTranslationKey = SystemMessageType::resolveTranslationKey(
                    $type,
                    $row['system_message_target_player_id'],
                    $viewerId,
                    $row['other_participant_id'],
                    ofBox: $row['box_name'] !== null,
                );
            }

            $price = ChatPuzzle::price($row['listing_type'], $row['listing_price'] !== null ? (float) $row['listing_price'] : null);
            $puzzle = match (true) {
                $row['puzzle_id'] === null, $row['puzzle_name'] === null => null,
                $row['box_name'] !== null => $box === null ? null : ChatPuzzle::ofBox($box, $price, $row['listing_currency']),
                $row['puzzle_image_hidden'] === true => null,
                default => new ChatPuzzle(
                    puzzleId: $row['puzzle_id'],
                    name: $row['puzzle_name'],
                    piecesCount: $row['puzzle_pieces_count'],
                    brand: $row['puzzle_brand'],
                    image: $row['puzzle_image'],
                    imageRatio: $row['puzzle_image_ratio'] !== null ? (float) $row['puzzle_image_ratio'] : null,
                    price: $price,
                    currency: $row['listing_currency'],
                ),
            };

            return new MessageView(
                messageId: $row['message_id'],
                senderId: $row['sender_id'],
                senderName: $row['sender_name'],
                senderAvatar: $row['sender_avatar'],
                content: $row['content'],
                sentAt: new DateTimeImmutable($row['sent_at']),
                readAt: $row['read_at'] !== null ? new DateTimeImmutable($row['read_at']) : null,
                isOwnMessage: $row['sender_id'] === $viewerId,
                isSystemMessage: $isSystemMessage,
                systemTranslationKey: $systemTranslationKey,
                puzzleId: $row['box_name'] === null ? $row['puzzle_id'] : null,
                puzzle: $puzzle,
                senderCode: $row['sender_code'],
                senderCountry: $row['sender_country'],
            );
        }, $data);

        return new MessagesPage(
            messages: $messages,
            hasOlderMessages: $hasOlderMessages,
        );
    }

    /**
     * The box the lines from the site are about - all of one conversation, so of one offer
     *
     * @param array<array<string, mixed>> $rows
     */
    private function boxOf(array $rows): null|OfferedBox
    {
        /** @var null|array{listing_id: null|string, puzzle_id: string, box_name: string} $line */
        $line = array_find($rows, static fn (array $row): bool => $row['box_name'] !== null && $row['puzzle_id'] !== null);

        return $line === null ? null : $this->offersInChats->inLine(new ChatOffer($line['listing_id'], $line['puzzle_id'], $line['box_name']));
    }
}
