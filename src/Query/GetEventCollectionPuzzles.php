<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\EventCollection\EventCollectionBringer;
use SpeedPuzzling\Web\Results\EventCollection\EventCollectionPuzzle;
use SpeedPuzzling\Web\Results\EventCollection\EventCollectionPuzzles;
use SpeedPuzzling\Web\Results\EventCollection\EventCollectionView;
use SpeedPuzzling\Web\Results\EventCollection\OwnEventPuzzle;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\SecretPuzzlesOnLists;
use SpeedPuzzling\Web\Value\OfferedPuzzle;
use SpeedPuzzling\Web\Value\PuzzleNames;

/**
 * The puzzles of an event's collection for one viewer (docs/features/collections/event-collections.md). Takes a view handed
 * out by EventCollectionAccess - whoever has one may see the list; what of it, is decided here:
 *
 * - their own entries always;
 * - nobody's who said they are not going any more (EventCollectionSql::hasLeft());
 * - nobody's with a block either way between them - the event's team gets those masked: they look after the list
 *   (the rule of an event's Community photos, GetEventPhotos);
 * - somebody with a private profile by name only where the event's list of participants names them, else masked;
 * - never a puzzle kept secret (`hide_until`), never a picture kept back (`hide_image_until`).
 *
 * The viewer's id comes from the view, not from the session.
 *
 * @phpstan-import-type BringerJsonRow from EventCollectionBringer
 */
readonly final class GetEventCollectionPuzzles
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private PrivateProfileAccess $privateProfileAccess,
        private SecretPuzzlesOnLists $secretPuzzlesOnLists,
    ) {
    }

    /**
     * The puzzles added last first. One statement.
     *
     * @param null|string $competitionId the event whose page asks: only offers brought there are "For sale here" (a series'
     *                                   collection stands on every date); null = any of its dates
     */
    public function newest(EventCollectionView $collection, int $limit, null|string $competitionId = null, int $offset = 0): EventCollectionPuzzles
    {
        return $this->fetch($collection, $limit, $offset, $competitionId, null);
    }

    /**
     * Who brings these puzzles, by puzzle id - the Puzzle Picker's cards
     *
     * @param list<string> $puzzleIds
     *
     * @return array<string, non-empty-list<EventCollectionBringer>>
     */
    public function bringersOf(EventCollectionView $collection, array $puzzleIds): array
    {
        $puzzleIds = array_values(array_filter($puzzleIds, Uuid::isValid(...)));

        if ($puzzleIds === []) {
            return [];
        }

        $bringers = [];

        foreach ($this->fetch($collection, count($puzzleIds), 0, null, $puzzleIds)->puzzles as $puzzle) {
            $bringers[$puzzle->puzzleId] = $puzzle->bringers;
        }

        return $bringers;
    }

    /**
     * @param null|list<string> $onlyPuzzleIds
     */
    private function fetch(EventCollectionView $collection, int $limit, int $offset, null|string $competitionId, null|array $onlyPuzzleIds): EventCollectionPuzzles
    {
        $onlyThese = $onlyPuzzleIds !== null ? 'WHERE shown.puzzle_id IN (:onlyPuzzleIds)' : '';
        $shown = $this->sqlShown($collection);
        $qualifies = GetMarketplaceEvents::SQL_QUALIFIES;
        $isDate = EventCollectionSql::isDateOf('ec', 'c');
        $sellerGoing = GetMarketplaceEvents::sqlPlayerGoing('c.id', 'offer.player_id');
        $offeredPuzzles = OfferedPuzzle::pairs();
        $offerShown = $this->secretPuzzlesOnLists->sqlOffer('offer') . $this->secretPuzzlesOnLists->sqlFoundBy('offered');
        $competitionId = $competitionId !== null && Uuid::isValid($competitionId) ? $competitionId : null;

        $query = <<<SQL
WITH {$shown},
-- The puzzles of this step first: who brings them and their offers are read for these only, not for the whole list
step AS (
    SELECT shown.puzzle_id, MAX(shown.added_at) AS last_added_at, COUNT(*) OVER () AS total
    FROM shown
    {$onlyThese}
    GROUP BY shown.puzzle_id
    ORDER BY last_added_at DESC, shown.puzzle_id
    LIMIT :limit OFFSET :offset
),
-- What is offered on its dates, read from the dates to the offers once - not asked for every person and puzzle
listing AS MATERIALIZED (
    SELECT DISTINCT ON (offer.player_id, offered.puzzle_id) offer.player_id, offered.puzzle_id, offer.listing_type, c.id AS event_id
    FROM event_collection ec
    JOIN competition c ON {$isDate}
    LEFT JOIN competition_series cs ON cs.id = c.series_id
    JOIN sell_swap_list_item_event offer_event ON offer_event.competition_id = c.id
    JOIN sell_swap_list_item offer ON offer.id = offer_event.sell_swap_list_item_id
    JOIN {$offeredPuzzles} offered ON offered.listing_id = offer.id
    WHERE ec.id = :collectionId
        AND offer.published_on_marketplace = true{$offerShown}
        AND offered.puzzle_id IN (SELECT step.puzzle_id FROM step)
        AND (CAST(:competitionId AS UUID) IS NULL OR c.id = CAST(:competitionId AS UUID))
        AND {$qualifies}
        AND {$sellerGoing}
    ORDER BY offer.player_id, offered.puzzle_id, c.date_from, c.id, offered.of_box
),
brought AS (
    SELECT shown.puzzle_id, json_agg(json_build_object(
            'entry_id', shown.entry_id,
            'player_id', shown.player_id,
            'player_name', shown.player_name,
            'player_code', shown.player_code,
            'player_country', shown.player_country,
            'mine', shown.mine,
            'listing_type', listing.listing_type,
            'listing_event_id', listing.event_id
        ) ORDER BY shown.added_at, shown.entry_id) AS bringers
    FROM step
    JOIN shown ON shown.puzzle_id = step.puzzle_id
    -- Never for a masked person (their id is NULL here): the offer would name them
    LEFT JOIN listing ON listing.player_id = shown.player_id AND listing.puzzle_id = shown.puzzle_id
    GROUP BY shown.puzzle_id
)
SELECT
    p.id AS puzzle_id,
    p.name AS puzzle_name,
    p.alternative_names AS puzzle_alternative_names,
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name AS manufacturer_name,
    brought.bringers,
    step.total
FROM step
JOIN brought ON brought.puzzle_id = step.puzzle_id
JOIN puzzle p ON p.id = step.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
ORDER BY step.last_added_at DESC, step.puzzle_id
SQL;

        $now = $this->clock->now();

        /**
         * @var list<array{
         *     puzzle_id: string,
         *     puzzle_name: string,
         *     puzzle_alternative_names: string,
         *     pieces_count: int,
         *     image: null|string,
         *     image_ratio: null|float,
         *     manufacturer_name: null|string,
         *     bringers: string,
         *     total: int,
         * }> $rows
         */
        $rows = $this->database->fetchAllAssociative($query, [
            'collectionId' => $collection->collectionId,
            'competitionId' => $competitionId,
            'limit' => $limit,
            'offset' => $offset,
            'now' => $now->format('Y-m-d H:i:s'),
            'marketplace_today' => $now->format('Y-m-d'),
            ...($onlyPuzzleIds !== null ? ['onlyPuzzleIds' => $onlyPuzzleIds] : []),
        ], $onlyPuzzleIds !== null ? ['onlyPuzzleIds' => ArrayParameterType::STRING] : []);

        return new EventCollectionPuzzles(
            puzzles: array_map(static function (array $row): EventCollectionPuzzle {
                /** @var non-empty-list<BringerJsonRow> $bringers */
                $bringers = json_decode($row['bringers'], true, flags: JSON_THROW_ON_ERROR);

                return new EventCollectionPuzzle(
                    puzzleId: $row['puzzle_id'],
                    puzzleName: $row['puzzle_name'],
                    puzzleAlternativeNames: PuzzleNames::fromJson($row['puzzle_alternative_names']),
                    manufacturerName: $row['manufacturer_name'],
                    piecesCount: $row['pieces_count'],
                    image: $row['image'],
                    imageRatio: $row['image_ratio'],
                    bringers: array_map(EventCollectionBringer::fromJsonRow(...), $bringers),
                );
            }, $rows),
            total: $rows[0]['total'] ?? 0,
        );
    }

    /**
     * The ids alone, for the Puzzle Picker ("Pick one for us") - exactly the puzzles the list shows this viewer
     *
     * @return list<string>
     */
    public function idsOf(EventCollectionView $collection): array
    {
        $shown = $this->sqlShown($collection);

        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn("WITH {$shown} SELECT DISTINCT shown.puzzle_id FROM shown", [
            'collectionId' => $collection->collectionId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        return $ids;
    }

    /**
     * The viewer's own puzzles, the last added first (EventCollectionEntry::MAX_PER_PERSON at most) - the adding page, and
     * what its search marks as added already
     *
     * @return list<OwnEventPuzzle>
     */
    public function ownPuzzles(EventCollectionView $collection): array
    {
        if ($collection->viewerId === null) {
            return [];
        }

        /** @var list<array{entry_id: string, puzzle_id: string, puzzle_name: string, pieces_count: int, image: null|string, image_ratio: null|float, manufacturer_name: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    entry.id AS entry_id,
    p.id AS puzzle_id,
    p.name AS puzzle_name,
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name AS manufacturer_name
FROM event_collection_entry entry
JOIN puzzle p ON p.id = entry.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
WHERE entry.collection_id = :collectionId
    AND entry.player_id = :viewerId
    AND (p.hide_until IS NULL OR p.hide_until <= :now::timestamp)
ORDER BY entry.added_at DESC, entry.id DESC
SQL, [
            'collectionId' => $collection->collectionId,
            'viewerId' => $collection->viewerId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        return array_map(static fn (array $row): OwnEventPuzzle => new OwnEventPuzzle(
            entryId: $row['entry_id'],
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            manufacturerName: $row['manufacturer_name'],
            piecesCount: $row['pieces_count'],
            image: $row['image'],
            imageRatio: $row['image_ratio'],
        ), $rows);
    }

    /**
     * How many puzzles wait in a collection, for its team before it is turned on again
     */
    public function countKept(string $collectionId): int
    {
        /** @var int $count */
        $count = $this->database->fetchOne(<<<SQL
SELECT COUNT(DISTINCT entry.puzzle_id)
FROM event_collection_entry entry
JOIN puzzle p ON p.id = entry.puzzle_id
WHERE entry.collection_id = :collectionId
    AND (p.hide_until IS NULL OR p.hide_until <= :now::timestamp)
SQL, [
            'collectionId' => $collectionId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        return $count;
    }

    public function collectionIdOf(string $entryId): null|string
    {
        if (Uuid::isValid($entryId) === false) {
            return null;
        }

        $collectionId = $this->database->fetchOne('SELECT collection_id FROM event_collection_entry WHERE id = :entryId', ['entryId' => $entryId]);

        return is_string($collectionId) ? $collectionId : null;
    }

    /**
     * The entry is on the list as this viewer sees it, and somebody else's
     */
    public function showsOthersEntry(EventCollectionView $collection, string $entryId): bool
    {
        $shown = $this->sqlShown($collection);

        return $this->database->fetchOne("WITH {$shown} SELECT 1 FROM shown WHERE shown.entry_id = :entryId AND NOT shown.mine", [
            'collectionId' => $collection->collectionId,
            'entryId' => $entryId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]) !== false;
    }

    /**
     * `shown`: the entries this viewer is shown, the people already masked. Bind :collectionId and :now.
     */
    private function sqlShown(EventCollectionView $collection): string
    {
        $viewer = EventCollectionSql::viewer($collection->viewerId);
        $blocked = EventCollectionSql::isBlocked($viewer, 'pl.id');
        $hasLeft = EventCollectionSql::hasLeft('ec', 'pl.id');
        $isListed = EventCollectionSql::isListedAsGoing('ec', 'pl.id');
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('pl');
        $forOthers = $collection->isOrganiser ? 'NOT adder.has_left' : 'NOT adder.has_left AND NOT adder.blocked';

        // Materialized: who they are to the viewer is asked once per person, not once per puzzle they bring
        return <<<SQL
adder AS MATERIALIZED (
    SELECT pl.id, pl.name, pl.code, pl.country,
        COALESCE(pl.id = {$viewer}, false) AS mine,
        {$blocked} AS blocked,
        {$hasLeft} AS has_left,
        ({$isPrivate} AND NOT {$isListed}) AS unlisted_private
    FROM player pl
    JOIN event_collection ec ON ec.id = :collectionId
    WHERE pl.id IN (SELECT person.player_id FROM event_collection_entry person WHERE person.collection_id = ec.id)
),
shown AS (
    SELECT entry.id AS entry_id, entry.puzzle_id, entry.added_at, adder.mine,
        CASE WHEN masked.is_masked THEN NULL ELSE adder.id END AS player_id,
        CASE WHEN masked.is_masked THEN NULL ELSE adder.name END AS player_name,
        CASE WHEN masked.is_masked THEN NULL ELSE adder.code END AS player_code,
        CASE WHEN masked.is_masked THEN NULL ELSE adder.country END AS player_country
    FROM event_collection_entry entry
    JOIN adder ON adder.id = entry.player_id
    JOIN puzzle kept ON kept.id = entry.puzzle_id
    CROSS JOIN LATERAL (SELECT (NOT adder.mine AND (adder.blocked OR adder.unlisted_private)) AS is_masked) masked
    WHERE entry.collection_id = :collectionId
        AND (adder.mine OR ({$forOthers}))
        AND (kept.hide_until IS NULL OR kept.hide_until <= :now::timestamp)
)
SQL;
    }
}
