<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\ConversationStatus;

readonly final class HasExistingConversation
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function acceptedBetween(string $playerAId, string $playerBId): bool
    {
        $query = <<<SQL
SELECT COUNT(*)
FROM conversation
WHERE (
    (initiator_id = :playerA AND recipient_id = :playerB)
    OR (initiator_id = :playerB AND recipient_id = :playerA)
)
AND status = :status
SQL;

        $result = $this->database
            ->executeQuery($query, [
                'playerA' => $playerAId,
                'playerB' => $playerBId,
                'status' => ConversationStatus::Accepted->value,
            ])
            ->fetchOne();

        return is_numeric($result) && (int) $result > 0;
    }

    /**
     * Has $playerId taken part in a conversation with $viewerId: accepted it, or written a message of their own. A request
     * they never answered does not count, whoever sent it.
     */
    public function withPartOf(string $playerId, string $viewerId): bool
    {
        $query = 'SELECT ' . self::sqlTookPart(':player', ':viewer');

        return $this->database
            ->executeQuery($query, [
                'viewer' => $viewerId,
                'player' => $playerId,
                'accepted' => ConversationStatus::Accepted->value,
            ])
            ->fetchOne() === true;
    }

    /**
     * The same rule as an SQL condition, for a list. Both arguments are SQL uuid expressions; the query binds `:accepted`.
     */
    public static function sqlTookPart(string $player, string $viewer): string
    {
        return <<<SQL
EXISTS (
    SELECT 1
    FROM conversation taken_part
    WHERE (
        (taken_part.initiator_id = {$viewer} AND taken_part.recipient_id = {$player})
        OR (taken_part.initiator_id = {$player} AND taken_part.recipient_id = {$viewer})
    )
    AND (
        taken_part.status = :accepted
        OR EXISTS (
            SELECT 1 FROM chat_message
            WHERE chat_message.conversation_id = taken_part.id AND chat_message.sender_id = {$player}
        )
    )
)
SQL;
    }
}
