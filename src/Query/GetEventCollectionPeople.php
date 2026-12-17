<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\EventCollection\EventCollectionPersonRow;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;

/**
 * The "Chosen people" of an event's collection, for the event's team on its settings page
 * (docs/features/collections/event-collections.md). Somebody whose profile is private to the viewer is a masked row without
 * any id of theirs.
 */
readonly final class GetEventCollectionPeople
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * @return list<EventCollectionPersonRow>
     */
    public function of(string $collectionId): array
    {
        if (Uuid::isValid($collectionId) === false) {
            return [];
        }

        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('chosen');

        /**
         * @var list<array{
         *     person_id: string,
         *     player_id: null|string,
         *     player_name: null|string,
         *     player_code: null|string,
         *     player_country: null|string,
         *     player_avatar: null|string,
         * }> $rows
         */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    person.id AS person_id,
    CASE WHEN {$isPrivate} THEN NULL ELSE chosen.id END AS player_id,
    CASE WHEN {$isPrivate} THEN NULL ELSE chosen.name END AS player_name,
    CASE WHEN {$isPrivate} THEN NULL ELSE chosen.code END AS player_code,
    CASE WHEN {$isPrivate} THEN NULL ELSE chosen.country END AS player_country,
    CASE WHEN {$isPrivate} THEN NULL ELSE chosen.avatar END AS player_avatar
FROM event_collection_person person
JOIN player chosen ON chosen.id = person.player_id
WHERE person.collection_id = :collectionId
ORDER BY person.added_at DESC, person.id DESC
SQL, ['collectionId' => $collectionId]);

        return array_map(EventCollectionPersonRow::fromDatabaseRow(...), $rows);
    }
}
