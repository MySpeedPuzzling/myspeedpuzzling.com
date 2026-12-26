<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;

readonly final class GetUserBlocks
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * The blocks the player made themselves - never the admin-imposed ones, which they must not
     * learn about (see docs/features/player-blocklist.md). `blocked_is_private` = the blocked player is masked for the
     * viewer (PrivateProfileAccess) - somebody blocked from what they shared (a gallery, or an event photo credited
     * "A puzzler", docs/features/galleries.md §4.3 "Block from content") whose profile the blocker never saw: the list
     * shows them masked - no name, code, picture or country. A row carries the block's own id (`block_id`, what
     * "Unblock" sends), never the blocked player's: it would tie an anonymous photo to a player (As built (E3)).
     *
     * @return array<array{block_id: string, blocked_name: null|string, blocked_code: string, blocked_avatar: null|string, blocked_country: null|string, blocked_at: string, blocked_is_private: bool}>
     */
    public function forPlayer(string $playerId): array
    {
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('p');
        $query = <<<SQL
SELECT
    ub.id AS block_id,
    p.name AS blocked_name,
    p.code AS blocked_code,
    p.avatar AS blocked_avatar,
    p.country AS blocked_country,
    ub.blocked_at,
    {$isPrivate} AS blocked_is_private
FROM user_block ub
JOIN player p ON ub.blocked_id = p.id
WHERE ub.blocker_id = :playerId
    AND ub.source = 'self'
ORDER BY ub.blocked_at DESC
SQL;

        /** @var array<array{block_id: string, blocked_name: null|string, blocked_code: string, blocked_avatar: null|string, blocked_country: null|string, blocked_at: string, blocked_is_private: bool}> */
        return $this->database
            ->executeQuery($query, ['playerId' => $playerId])
            ->fetchAllAssociative();
    }

    public function isBlocked(string $blockerId, string $blockedId): bool
    {
        $query = <<<SQL
SELECT COUNT(*) FROM user_block WHERE blocker_id = :blockerId AND blocked_id = :blockedId
SQL;

        $result = $this->database
            ->executeQuery($query, ['blockerId' => $blockerId, 'blockedId' => $blockedId])
            ->fetchOne();

        return is_numeric($result) && (int) $result > 0;
    }

    /**
     * Did the player block them - never an admin-imposed block, which the player must not learn about.
     */
    public function hasBlockedThemselves(string $blockerId, string $blockedId): bool
    {
        return $this->database
            ->executeQuery(
                "SELECT 1 FROM user_block WHERE blocker_id = :blockerId AND blocked_id = :blockedId AND source = 'self'",
                ['blockerId' => $blockerId, 'blockedId' => $blockedId],
            )
            ->fetchOne() !== false;
    }

    /**
     * Players who block any of the given players. For write-side handlers, which may run with no
     * viewer at all - what a signed-in viewer is shown is HiddenPlayers' job.
     *
     * @param list<string> $playerIds
     * @return list<string>
     */
    public function blockersOf(array $playerIds): array
    {
        if ($playerIds === []) {
            return [];
        }

        /** @var list<string> */
        return $this->database
            ->executeQuery(
                'SELECT DISTINCT blocker_id FROM user_block WHERE blocked_id IN (:playerIds)',
                ['playerIds' => $playerIds],
                ['playerIds' => ArrayParameterType::STRING],
            )
            ->fetchFirstColumn();
    }

    /**
     * Of the given players: those with a block between them and the player, **in either direction** - whoever
     * blocks whom. For write-side code that must leave both alone and must not tell the two cases apart
     * (docs/features/data-import/people.md "Safeguards").
     *
     * @param list<string> $otherPlayerIds
     * @return list<string>
     */
    public function blockedEitherWay(string $playerId, array $otherPlayerIds): array
    {
        if ($otherPlayerIds === []) {
            return [];
        }

        /** @var list<string> */
        return $this->database
            ->executeQuery(
                <<<SQL
SELECT DISTINCT CASE WHEN blocker_id = :playerId THEN blocked_id ELSE blocker_id END
FROM user_block
WHERE (blocker_id = :playerId AND blocked_id IN (:otherIds))
    OR (blocked_id = :playerId AND blocker_id IN (:otherIds))
SQL,
                ['playerId' => $playerId, 'otherIds' => $otherPlayerIds],
                ['otherIds' => ArrayParameterType::STRING],
            )
            ->fetchFirstColumn();
    }
}
