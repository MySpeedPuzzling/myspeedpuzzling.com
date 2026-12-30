<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\CollectionItemOverview;
use SpeedPuzzling\Web\Results\CollectionListEntry;
use SpeedPuzzling\Web\Services\SecretPuzzlesOnLists;
use SpeedPuzzling\Web\Value\OpenCollectionItem;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

readonly final class GetCollectionItems
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private SecretPuzzlesOnLists $secretPuzzlesOnLists,
    ) {
    }

    /**
     * What is on the list now (OpenCollectionItem) - the page for everybody, the API, the labels. The finished ones are
     * the owner's alone: GetDoneCollectionItems.
     *
     * @param null|list<string> $puzzleIds Only these of its puzzles - one that is not on the list is left out
     * @return array<CollectionItemOverview>
     */
    public function byCollectionAndPlayer(null|string $collectionId, string $playerId, null|array $puzzleIds = null): array
    {
        if ($puzzleIds === []) {
            return [];
        }

        $collectionCondition = $collectionId === null
            ? 'ci.collection_id IS NULL'
            : 'ci.collection_id = :collectionId';

        $params = ['playerId' => $playerId, 'now' => $this->clock->now()->format('Y-m-d H:i:s')];
        if ($collectionId !== null) {
            $params['collectionId'] = $collectionId;
        }

        $these = '';
        if ($puzzleIds !== null) {
            $these = ' AND ci.puzzle_id = ANY(:puzzleIds::uuid[])';
            $params['puzzleIds'] = '{' . implode(',', $puzzleIds) . '}';
        }

        $open = OpenCollectionItem::condition('ci');
        $addedAt = self::sqlAddedAt('ci');
        $shown = $this->secretPuzzlesOnLists->sqlInCollections('ci', $playerId);
        $codes = PuzzleSecrecy::sqlCodes('p', 'search_codes');
        $ean = PuzzleSecrecy::sqlCodes('p', 'ean');

        $query = <<<SQL
SELECT
    ci.id as collection_item_id,
    ci.comment,
    ci.copies,
    {$addedAt} AS added_at,
    ci.added_by_someone_else,
    p.id as puzzle_id,
    p.name as puzzle_name,
    p.alternative_names as puzzle_alternative_names,
    p.search_names,
    {$codes},
    {$ean},
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name as manufacturer_name
FROM collection_item ci
JOIN puzzle p ON ci.puzzle_id = p.id
LEFT JOIN manufacturer m ON p.manufacturer_id = m.id
WHERE ci.player_id = :playerId AND {$collectionCondition} AND {$open}{$shown}{$these}
ORDER BY {$addedAt} DESC, ci.id DESC
SQL;

        $data = $this->database
            ->executeQuery($query, $params)
            ->fetchAllAssociative();

        return array_map(static function (array $row): CollectionItemOverview {
            /** @var array{
             *     collection_item_id: string,
             *     comment: string|null,
             *     copies: int,
             *     added_at: string,
             *     added_by_someone_else: bool,
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_alternative_names: string,
             *     search_names: null|string,
             *     search_codes: null|string,
             *     ean: null|string,
             *     pieces_count: int,
             *     image: string|null,
             *     image_ratio: string|null,
             *     manufacturer_name: string|null,
             * } $row
             */

            return new CollectionItemOverview(
                collectionItemId: $row['collection_item_id'],
                puzzleId: $row['puzzle_id'],
                puzzleName: $row['puzzle_name'],
                puzzleAlternativeNames: PuzzleNames::fromJson($row['puzzle_alternative_names']),
                searchNames: $row['search_names'],
                searchCodes: $row['search_codes'],
                piecesCount: $row['pieces_count'],
                manufacturerName: $row['manufacturer_name'],
                image: $row['image'],
                imageRatio: $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
                comment: $row['comment'],
                addedAt: new DateTimeImmutable($row['added_at']),
                copies: $row['copies'],
                ean: $row['ean'],
                addedBySomeoneElse: $row['added_by_someone_else'],
            );
        }, $data);
    }

    /**
     * The same list as byCollectionAndPlayer(), in the same order, with what a search, a filter and an order need of each puzzle
     * and nothing else (Services\CollectionListData) - the comments only for the owner, whose search finds them.
     *
     * @return list<CollectionListEntry>
     */
    public function entriesOf(null|string $collectionId, string $playerId, bool $withComments = false): array
    {
        $codes = PuzzleSecrecy::sqlCodes('p', 'search_codes');
        $ean = PuzzleSecrecy::sqlCodes('p', 'ean');

        $comment = $withComments ? 'ci.comment' : 'NULL::text AS comment';

        /** @var list<array{puzzle_id: string, puzzle_name: string, search_names: null|string, search_codes: null|string, ean: null|string, pieces_count: int, manufacturer_name: null|string, comment: null|string, added_item_id: null|string}> $rows */
        $rows = $this->list($collectionId, $playerId, <<<SQL
p.id AS puzzle_id, p.name AS puzzle_name, p.search_names, {$codes}, {$ean}, p.pieces_count, m.name AS manufacturer_name, {$comment},
CASE WHEN ci.added_by_someone_else THEN ci.id END AS added_item_id
SQL, 'JOIN puzzle p ON ci.puzzle_id = p.id LEFT JOIN manufacturer m ON p.manufacturer_id = m.id', ['now' => $this->clock->now()->format('Y-m-d H:i:s')]);

        return array_map(static fn (array $row): CollectionListEntry => new CollectionListEntry(
            puzzleId: $row['puzzle_id'],
            name: $row['puzzle_name'],
            searchNames: $row['search_names'] ?? '',
            searchCodes: $row['search_codes'] ?? '',
            piecesCount: $row['pieces_count'],
            brandName: $row['manufacturer_name'],
            ean: $row['ean'],
            comment: $row['comment'],
            addedItemId: $row['added_item_id'],
        ), $rows);
    }

    /**
     * The puzzles of byCollectionAndPlayer(), in the same order
     *
     * @return list<string>
     */
    public function puzzleIdsOf(null|string $collectionId, string $playerId): array
    {
        return array_map(
            static fn (array $row): string => is_string($row['puzzle_id']) ? $row['puzzle_id'] : '',
            $this->list($collectionId, $playerId, 'ci.puzzle_id'),
        );
    }

    /**
     * @param array<string, string> $params
     * @return list<array<string, mixed>>
     */
    private function list(null|string $collectionId, string $playerId, string $columns, string $joins = '', array $params = []): array
    {
        $params['playerId'] = $playerId;
        $collectionCondition = 'ci.collection_id IS NULL';

        if ($collectionId !== null) {
            $collectionCondition = 'ci.collection_id = :collectionId';
            $params['collectionId'] = $collectionId;
        }

        $open = OpenCollectionItem::condition('ci');
        $addedAt = self::sqlAddedAt('ci');
        $shown = $this->secretPuzzlesOnLists->sqlInCollections('ci', $playerId);

        return $this->database
            ->executeQuery(
                <<<SQL
SELECT {$columns}
FROM collection_item ci
{$joins}
WHERE ci.player_id = :playerId AND {$collectionCondition} AND {$open}{$shown}
ORDER BY {$addedAt} DESC, ci.id DESC
SQL,
                $params,
            )
            ->fetchAllAssociative();
    }

    /**
     * How many copies of a puzzle the player owns: the largest number of copies over their items of it, 0 when no
     * collection of their own puzzles holds it (OwnedCollectionItem, as SoldCopyLeavesHome) (docs/features/collections/home-collection/README.md "One player, one puzzle, one
     * collection - the copies"). The sold dialog decides on it.
     */
    public function ownedCopies(string $playerId, string $puzzleId): int
    {
        return $this->ownedCopiesOf($playerId, [$puzzleId])[$puzzleId] ?? 0;
    }

    /**
     * The same for several puzzles at once, every one of a box
     *
     * @param array<string> $puzzleIds
     * @return array<string, int> by puzzle, without those the player does not own
     */
    public function ownedCopiesOf(string $playerId, array $puzzleIds): array
    {
        /** @var array<string, int> $copies */
        $copies = $this->database
            ->executeQuery(
                'SELECT ci.puzzle_id, MAX(ci.copies) FROM collection_item ci WHERE ci.player_id = :playerId AND ci.puzzle_id = ANY(:puzzleIds) AND ' . OwnedCollectionItem::condition('ci') . ' GROUP BY ci.puzzle_id',
                ['playerId' => $playerId, 'puzzleIds' => '{' . implode(',', $puzzleIds) . '}'],
            )
            ->fetchAllKeyValue();

        return $copies;
    }

    /**
     * The number of byCollectionAndPlayer() - a count with the finished items would tell visitors about them.
     */
    public function countByCollectionAndPlayer(null|string $collectionId, string $playerId): int
    {
        $collectionCondition = $collectionId === null
            ? 'ci.collection_id IS NULL'
            : 'ci.collection_id = :collectionId';

        $params = ['playerId' => $playerId];
        if ($collectionId !== null) {
            $params['collectionId'] = $collectionId;
        }

        $open = OpenCollectionItem::condition('ci');
        $shown = $this->secretPuzzlesOnLists->sqlInCollections('ci', $playerId);

        $query = <<<SQL
SELECT COUNT(*) as item_count
FROM collection_item ci
WHERE ci.player_id = :playerId AND {$collectionCondition} AND {$open}{$shown}
SQL;

        $result = $this->database
            ->executeQuery($query, $params)
            ->fetchOne();

        return is_numeric($result) ? (int) $result : 0;
    }

    /**
     * The puzzle's card on the page of one collection - null when it is not on it (any more).
     */
    public function getByPuzzleIdAndPlayerId(string $puzzleId, string $playerId, null|string $collectionId = null): null|CollectionItemOverview
    {
        $collectionCondition = $collectionId === null
            ? 'ci.collection_id IS NULL'
            : 'ci.collection_id = :collectionId';

        $params = ['playerId' => $playerId, 'puzzleId' => $puzzleId, 'now' => $this->clock->now()->format('Y-m-d H:i:s')];
        if ($collectionId !== null) {
            $params['collectionId'] = $collectionId;
        }

        $open = OpenCollectionItem::condition('ci');
        $addedAt = self::sqlAddedAt('ci');
        $codes = PuzzleSecrecy::sqlCodes('p', 'search_codes');
        $ean = PuzzleSecrecy::sqlCodes('p', 'ean');

        $query = <<<SQL
SELECT
    ci.id as collection_item_id,
    ci.comment,
    ci.copies,
    {$addedAt} AS added_at,
    ci.added_by_someone_else,
    p.id as puzzle_id,
    p.name as puzzle_name,
    p.alternative_names as puzzle_alternative_names,
    p.search_names,
    {$codes},
    {$ean},
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name as manufacturer_name
FROM collection_item ci
JOIN puzzle p ON ci.puzzle_id = p.id
LEFT JOIN manufacturer m ON p.manufacturer_id = m.id
WHERE ci.player_id = :playerId AND ci.puzzle_id = :puzzleId AND {$collectionCondition} AND {$open}
SQL;

        /** @var array{
         *     collection_item_id: string,
         *     comment: string|null,
         *     copies: int,
         *     added_at: string,
         *     added_by_someone_else: bool,
         *     puzzle_id: string,
         *     puzzle_name: string,
         *     puzzle_alternative_names: string,
         *     search_names: null|string,
         *     search_codes: null|string,
         *     ean: null|string,
         *     pieces_count: int,
         *     image: string|null,
         *     image_ratio: string|null,
         *     manufacturer_name: string|null,
         * }|false $row
         */
        $row = $this->database
            ->executeQuery($query, $params)
            ->fetchAssociative();

        if ($row === false) {
            return null;
        }

        return new CollectionItemOverview(
            collectionItemId: $row['collection_item_id'],
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            puzzleAlternativeNames: PuzzleNames::fromJson($row['puzzle_alternative_names']),
            searchNames: $row['search_names'],
            searchCodes: $row['search_codes'],
            piecesCount: $row['pieces_count'],
            manufacturerName: $row['manufacturer_name'],
            image: $row['image'],
            imageRatio: $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
            comment: $row['comment'],
            addedAt: new DateTimeImmutable($row['added_at']),
            copies: $row['copies'],
            ean: $row['ean'],
            addedBySomeoneElse: $row['added_by_someone_else'],
        );
    }

    /**
     * Since when a puzzle is on the list for everybody who sees it. One the owner had finished and somebody else added
     * once more came with that: its older date would tell that it had been there before.
     */
    private static function sqlAddedAt(string $alias): string
    {
        return "CASE WHEN {$alias}.earlier_done_at IS NULL THEN {$alias}.added_at ELSE COALESCE({$alias}.open_since, {$alias}.added_at) END";
    }
}
