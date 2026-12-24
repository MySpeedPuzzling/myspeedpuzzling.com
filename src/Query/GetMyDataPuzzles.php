<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Results\Export\ExportablePuzzle;
use SpeedPuzzling\Web\Results\MyData\MyDataPage;
use SpeedPuzzling\Web\Results\MyData\MyDataPuzzleFacts;
use SpeedPuzzling\Web\Results\MyData\MyDataPuzzleRow;
use SpeedPuzzling\Web\Results\OwnFieldFilter\OwnFilterField;
use SpeedPuzzling\Web\Services\OwnFieldFilter\OwnFieldFilterSql;
use SpeedPuzzling\Web\Services\PuzzleTextSearch;
use SpeedPuzzling\Web\Value\MyDataCriteria;
use SpeedPuzzling\Web\Value\MyDataSort;
use SpeedPuzzling\Web\Value\MyDataTab;

/**
 * The puzzles of the signed-in player's collections - the main one and the custom ones, private ones and those of a
 * lapsed membership included - and their wish list, as a table (docs/features/my-data.md). Own data, like the export:
 * the caller passes the id of the player who is signed in, never an id from a URL.
 *
 * The items' columns are named one by one - what the owner wrote into their own fields on an item is read by
 * the viewer-bound reader of those values alone, never selected here. A filter or sort by an own field
 * (docs/features/own-field-filters.md) pastes in the conditions and order OwnFieldFilterSql hands it, on the signed-in
 * player's own items (`item.player_id = :playerId`) - the collection tab only, a wish list row has none. "Solved N× · best time" comes from the export's one aggregate
 * (GetExportablePuzzleSolveSummary) over the page's puzzles: two statements per page whatever the size of the library.
 */
readonly final class GetMyDataPuzzles
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private GetExportablePuzzleSolveSummary $getSolveSummary,
        private string $uploadedAssetsBaseUrl,
    ) {
    }

    /**
     * How many rows each of the two tables has at all, and whether any of the collections' has a comment.
     */
    public function facts(string $playerId): MyDataPuzzleFacts
    {
        if (Uuid::isValid($playerId) === false) {
            return new MyDataPuzzleFacts();
        }

        $query = <<<SQL
SELECT
    (SELECT COUNT(*) FROM collection_item ci WHERE ci.player_id = :playerId) AS collection_items,
    (SELECT COUNT(*) FROM wish_list_item wli WHERE wli.player_id = :playerId) AS wish_list,
    EXISTS (SELECT 1 FROM collection_item ci WHERE ci.player_id = :playerId AND btrim(ci.comment) <> '') AS comments
SQL;

        /** @var false|array{collection_items: int|string, wish_list: int|string, comments: bool} $row */
        $row = $this->database->executeQuery($query, ['playerId' => $playerId])->fetchAssociative();

        return $row === false ? new MyDataPuzzleFacts() : new MyDataPuzzleFacts(
            collectionItems: (int) $row['collection_items'],
            wishList: (int) $row['wish_list'],
            hasComments: $row['comments'],
        );
    }

    /**
     * @return MyDataPage<MyDataPuzzleRow>
     */
    public function page(string $playerId, MyDataCriteria $criteria, null|OwnFieldFilterSql $ownFields = null): MyDataPage
    {
        if (Uuid::isValid($playerId) === false) {
            return new MyDataPage([], 0, 1);
        }

        if ($criteria->tab === MyDataTab::WishList) {
            $ownFields = null;
        }

        $page = $this->fetch($playerId, $criteria, $ownFields);

        // A page behind the last row (an old link, a row removed meanwhile): the first page instead of an empty one
        if ($page->rows === [] && $criteria->page > 1) {
            $page = $this->fetch($playerId, $criteria->onPage(1), $ownFields);
        }

        return $page;
    }

    /**
     * The counts per value of the player's countable own fields over the collection puzzles every other filter leaves
     * (docs/features/own-field-filters.md F2) - one statement for all of them.
     *
     * @param list<OwnFilterField> $fields
     * @return array<string, array<string, int>> field id => raw value ('' = not filled) => items
     */
    public function ownFieldCounts(string $playerId, MyDataCriteria $criteria, OwnFieldFilterSql $ownFields, array $fields): array
    {
        if (Uuid::isValid($playerId) === false || $fields === [] || $criteria->tab !== MyDataTab::Puzzles) {
            return [];
        }

        [$conditions, $parameters] = $this->filtering($playerId, $criteria);
        $where = implode("\n    AND ", $conditions);

        $counts = $ownFields->countsOver('', <<<SQL
FROM collection_item item
    INNER JOIN puzzle p ON p.id = item.puzzle_id
    LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
    WHERE {$where}
SQL, $fields);

        $rows = $this->database->executeQuery($counts['sql'], [...$parameters, ...$counts['parameters']], $counts['types'])->fetchAllAssociative();

        return OwnFieldFilterSql::countsOf($rows);
    }

    /**
     * Every filter but the own fields' - the page and the counts narrow alike.
     *
     * @return array{list<string>, array<string, mixed>}
     */
    private function filtering(string $playerId, MyDataCriteria $criteria): array
    {
        $now = $this->clock->now();
        $wishList = $criteria->tab === MyDataTab::WishList;
        $conditions = ['item.player_id = :playerId'];
        $parameters = [
            'playerId' => $playerId,
            'now' => $now->format('Y-m-d H:i:s'),
        ];

        $search = PuzzleTextSearch::fromUserInput($criteria->search);

        if ($criteria->search !== null && $search->isEmpty() === false) {
            // The catalogue's own search rule for the puzzle's names and codes, or the brand's name holds the text
            $conditions[] = '(' . $search->condition('p') . ' OR m.name ILIKE :brandContains)';
            $parameters = [...$parameters, ...$search->parameters($now)];
            $parameters['brandContains'] = '%' . addcslashes($criteria->search, '%_\\') . '%';
        }

        if ($criteria->pieces?->minPieces !== null) {
            $conditions[] = 'p.pieces_count >= :minPieces';
            $parameters['minPieces'] = $criteria->pieces->minPieces;
        }

        if ($criteria->pieces?->maxPieces !== null) {
            $conditions[] = 'p.pieces_count <= :maxPieces';
            $parameters['maxPieces'] = $criteria->pieces->maxPieces;
        }

        if ($wishList === false && $criteria->collectionId === Collection::SYSTEM_ID) {
            $conditions[] = 'item.collection_id IS NULL';
        } elseif ($wishList === false && $criteria->collectionId !== null) {
            $conditions[] = 'item.collection_id = :collectionId';
            $parameters['collectionId'] = $criteria->collectionId;
        }

        if ($wishList === false && $criteria->withComment) {
            $conditions[] = "item.comment IS NOT NULL AND btrim(item.comment) <> ''";
        }

        return [$conditions, $parameters];
    }

    /**
     * @return MyDataPage<MyDataPuzzleRow>
     */
    private function fetch(string $playerId, MyDataCriteria $criteria, null|OwnFieldFilterSql $ownFields): MyDataPage
    {
        $wishList = $criteria->tab === MyDataTab::WishList;
        [$conditions, $parameters] = $this->filtering($playerId, $criteria);
        $types = [];
        $ownOrder = null;

        if ($ownFields !== null && $ownFields->isUsed()) {
            $conditions = [...$conditions, ...$ownFields->where()];
            $parameters = [...$parameters, ...$ownFields->parameters];
            $types = $ownFields->types;
            $ownOrder = $ownFields->orderBy;
        }

        $where = implode("\n    AND ", $conditions);
        $direction = $criteria->descending ? 'DESC' : 'ASC';

        // Every order ends on the item's id: equal values never straddle two pages
        $orderBy = $ownOrder !== null
            ? "{$ownOrder} {$direction} NULLS LAST, item.added_at DESC, item.id"
            : match ($criteria->sort) {
                MyDataSort::Pieces => "p.pieces_count {$direction}, p.name, item.id",
                MyDataSort::Name => "p.name {$direction}, item.id",
                MyDataSort::Brand => "m.name {$direction} NULLS LAST, p.name, item.id",
                default => "item.added_at {$direction}, item.id",
            };

        $puzzleColumns = ExportablePuzzle::SQL_COLUMNS;
        $limit = MyDataCriteria::PAGE_SIZE;
        $offset = $criteria->offset();

        // A wish list row has no collection, comment or lending - the same shape, so one mapper serves both
        $itemColumns = $wishList
            ? <<<SQL
    NULL AS collection_id,
    NULL AS collection_name,
    NULL AS comment,
    NULL AS copies,
    false AS lent_out,
SQL
            : <<<SQL
    item.collection_id,
    c.name AS collection_name,
    item.comment,
    item.copies,
    EXISTS (
        SELECT 1
        FROM lent_puzzle lp
        WHERE lp.owner_player_id = :playerId
            AND lp.puzzle_id = item.puzzle_id
    ) AS lent_out,
SQL;

        $from = $wishList
            ? 'wish_list_item item'
            : "collection_item item\nLEFT JOIN collection c ON c.id = item.collection_id";

        $query = <<<SQL
SELECT
    item.id AS item_id,
    item.added_at,
{$itemColumns}
    {$puzzleColumns},
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    COUNT(*) OVER () AS total
FROM {$from}
INNER JOIN puzzle p ON p.id = item.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
WHERE {$where}
ORDER BY {$orderBy}
LIMIT {$limit} OFFSET {$offset}
SQL;

        $rows = $this->database->executeQuery($query, $parameters, $types)->fetchAllAssociative();

        /** @var list<string> $puzzleIds */
        $puzzleIds = array_column($rows, 'puzzle_id');
        $solved = $this->getSolveSummary->forPuzzles($playerId, $puzzleIds);

        $items = [];
        $total = 0;

        foreach ($rows as $row) {
            $puzzle = ExportablePuzzle::fromDatabaseRow($row, $this->uploadedAssetsBaseUrl);

            if ($puzzle === null) {
                continue;
            }

            /** @var int|string $rowTotal */
            $rowTotal = $row['total'];
            $total = (int) $rowTotal;
            $items[] = MyDataPuzzleRow::fromDatabaseRow($row, $puzzle, $solved[$puzzle->puzzleId] ?? null);
        }

        return new MyDataPage($items, $total, $criteria->page);
    }
}
