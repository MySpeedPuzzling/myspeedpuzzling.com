<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\HomeFeed\FeedMember;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;

/**
 * Customize feed → Hidden players: the people the viewer muted in the feed, in the order they were hidden. A player who
 * became private to the viewer is a masked "Hidden Puzzler" with no id or code (like the blocklist page); a player
 * blocked either way is left out - the block hides them already, and the mute stays stored. One statement.
 */
readonly final class GetFeedHiddenPlayers
{
    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * @param list<string> $hiddenPlayerIds
     * @return array<int, FeedMember> position in the stored list => the person
     */
    public function of(string $viewerId, array $hiddenPlayerIds): array
    {
        $ids = array_values(array_filter($hiddenPlayerIds, static fn (string $id): bool => Uuid::isValid($id)));

        if ($ids === []) {
            return [];
        }

        /** @var list<array{id: string, name: null|string, code: string, avatar: null|string, country: null|string, is_private: bool}> $rows */
        $rows = $this->database->executeQuery(
            "SELECT p.id, p.name, p.code, p.avatar, p.country, {$this->privateProfileAccess->sqlIsPrivate('p')} AS is_private
            FROM player p
            WHERE p.id IN (:ids){$this->hiddenPlayers->sqlExclude('p.id')}
                AND NOT EXISTS (
                    SELECT 1 FROM user_block ub
                    WHERE (ub.blocker_id = p.id AND ub.blocked_id = CAST(:viewerId AS UUID))
                        OR (ub.blocker_id = CAST(:viewerId AS UUID) AND ub.blocked_id = p.id)
                )",
            ['ids' => $ids, 'viewerId' => Uuid::isValid($viewerId) ? $viewerId : Uuid::NIL],
            ['ids' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        $byId = [];

        foreach ($rows as $row) {
            $byId[strtolower($row['id'])] = $row['is_private']
                ? FeedMember::masked()
                : new FeedMember($row['id'], $row['name'], $row['code'], $row['avatar'], $row['country'], false);
        }

        $listed = [];

        foreach ($hiddenPlayerIds as $position => $id) {
            if (isset($byId[strtolower($id)])) {
                $listed[$position] = $byId[strtolower($id)];
            }
        }

        return $listed;
    }
}
