<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\BorrowRequest\ClubsAskSql;
use SpeedPuzzling\Web\Services\CollectionAccess;

/**
 * For handlers, asked afresh: which librarians a request to borrow goes to, and what of it one of them may answer
 * (docs/features/collections/organization-collections.md O30). Both by the rule of the pages, ClubsAskSql::isForLibrarian().
 */
readonly final class GetLibrariansAsks
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The librarians of these collections who answer requests: not on the team (it is told anyway), without a block in either
     * direction with the asker.
     *
     * @param list<string> $collectionIds
     * @return list<string> player ids
     */
    public function toldAbout(string $organizationId, array $collectionIds, string $askerId): array
    {
        if ($collectionIds === []) {
            return [];
        }

        $onTeam = CollectionAccess::sqlOnTeam(':organizationId', 'looks_after.player_id');
        $isBlocked = EventCollectionSql::isBlocked(':askerId', 'looks_after.player_id');

        /** @var list<string> $playerIds */
        $playerIds = $this->database->executeQuery(
            <<<SQL
SELECT DISTINCT looks_after.player_id
FROM collection_librarian looks_after
JOIN collection asked_from ON asked_from.id = looks_after.collection_id
WHERE looks_after.collection_id = ANY(:collectionIds)
    AND asked_from.organization_id = :organizationId
    AND asked_from.librarians_answer_requests
    AND looks_after.player_id <> :askerId
    AND NOT {$onTeam}
    AND NOT {$isBlocked}
ORDER BY looks_after.player_id
SQL,
            [
                'organizationId' => $organizationId,
                'askerId' => $askerId,
                'collectionIds' => '{' . implode(',', $collectionIds) . '}',
            ],
        )->fetchFirstColumn();

        return $playerIds;
    }

    /**
     * @return list<string> ids of the request's puzzles (BorrowRequestItem) this librarian answers, whatever their status
     */
    public function itemIds(string $requestId, string $playerId): array
    {
        if (Uuid::isValid($requestId) === false || Uuid::isValid($playerId) === false) {
            return [];
        }

        $isForLibrarian = ClubsAskSql::isForLibrarian('item', ':playerId');

        /** @var list<string> $itemIds */
        $itemIds = $this->database->executeQuery(
            "SELECT item.id FROM borrow_request_item item WHERE item.request_id = :requestId AND {$isForLibrarian} ORDER BY item.id",
            ['requestId' => $requestId, 'playerId' => $playerId],
        )->fetchFirstColumn();

        return $itemIds;
    }
}
