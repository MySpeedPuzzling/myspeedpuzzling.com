<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\CollectionListEntry;
use SpeedPuzzling\Web\Results\WishListItemOverview;
use SpeedPuzzling\Web\Services\SecretPuzzlesOnLists;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

readonly final class GetWishListItems
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private SecretPuzzlesOnLists $secretPuzzlesOnLists,
    ) {
    }

    /**
     * @param null|list<string> $puzzleIds Only these of the list, in its order
     * @return list<WishListItemOverview>
     */
    public function byPlayerId(string $playerId, null|array $puzzleIds = null): array
    {
        if ($puzzleIds === []) {
            return [];
        }

        $codes = PuzzleSecrecy::sqlCodes('p', 'search_codes');

        $data = $this->wishedList($playerId, <<<SQL
    wli.id as wish_list_item_id,
    wli.remove_on_collection_add,
    wli.added_at,
    p.id as puzzle_id,
    p.name as puzzle_name,
    p.alternative_names as puzzle_alternative_names,
    p.search_names,
    {$codes},
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name as manufacturer_name
SQL, ['now' => $this->clock->now()->format('Y-m-d H:i:s')], $puzzleIds);

        return array_map(static function (array $row): WishListItemOverview {
            /** @var array{
             *     wish_list_item_id: string,
             *     remove_on_collection_add: bool,
             *     added_at: string,
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_alternative_names: string,
             *     search_names: null|string,
             *     search_codes: null|string,
             *     pieces_count: int,
             *     image: string|null,
             *     image_ratio: string|null,
             *     manufacturer_name: string|null,
             * } $row
             */

            return new WishListItemOverview(
                wishListItemId: $row['wish_list_item_id'],
                puzzleId: $row['puzzle_id'],
                puzzleName: $row['puzzle_name'],
                puzzleAlternativeNames: PuzzleNames::fromJson($row['puzzle_alternative_names']),
                searchNames: $row['search_names'],
                searchCodes: $row['search_codes'],
                piecesCount: $row['pieces_count'],
                manufacturerName: $row['manufacturer_name'],
                image: $row['image'],
                imageRatio: $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
                removeOnCollectionAdd: (bool) $row['remove_on_collection_add'],
                addedAt: new DateTimeImmutable($row['added_at']),
            );
        }, $data);
    }

    /**
     * The puzzles of byPlayerId(), in the same order
     *
     * @return list<string>
     */
    public function puzzleIdsOf(string $playerId): array
    {
        return array_map(
            static fn (array $row): string => is_string($row['puzzle_id']) ? $row['puzzle_id'] : '',
            $this->wishedList($playerId, 'p.id as puzzle_id'),
        );
    }

    /**
     * What the search and the filters read of every puzzle of byPlayerId(), in the same order (Services\CollectionListData)
     *
     * @return list<CollectionListEntry>
     */
    public function entriesOf(string $playerId): array
    {
        $codes = PuzzleSecrecy::sqlCodes('p', 'search_codes');

        /** @var list<array{puzzle_id: string, puzzle_name: string, search_names: null|string, search_codes: null|string, pieces_count: int, manufacturer_name: null|string}> $rows */
        $rows = $this->wishedList($playerId, <<<SQL
    p.id as puzzle_id,
    p.name as puzzle_name,
    p.search_names,
    {$codes},
    p.pieces_count,
    m.name as manufacturer_name
SQL, ['now' => $this->clock->now()->format('Y-m-d H:i:s')]);

        return array_map(static fn (array $row): CollectionListEntry => new CollectionListEntry(
            puzzleId: $row['puzzle_id'],
            name: $row['puzzle_name'],
            searchNames: $row['search_names'] ?? '',
            searchCodes: $row['search_codes'] ?? '',
            piecesCount: $row['pieces_count'],
            brandName: $row['manufacturer_name'],
            // The page says no barcode of a wished puzzle
            ean: null,
        ), $rows);
    }

    /**
     * The one statement of the list: which puzzles, in which order
     *
     * @param array<string, string> $params What the columns need
     * @param null|non-empty-list<string> $puzzleIds
     * @return list<array<string, mixed>>
     */
    private function wishedList(string $playerId, string $columns, array $params = [], null|array $puzzleIds = null): array
    {
        $shown = $this->secretPuzzlesOnLists->sqlOnListOf($playerId, 'wli.puzzle_id');
        $only = $puzzleIds === null ? '' : ' AND wli.puzzle_id IN (:puzzleIds)';

        return $this->database
            ->executeQuery(
                <<<SQL
SELECT
{$columns}
FROM wish_list_item wli
JOIN puzzle p ON wli.puzzle_id = p.id
LEFT JOIN manufacturer m ON p.manufacturer_id = m.id
WHERE wli.player_id = :playerId{$shown}{$only}
ORDER BY wli.added_at DESC, wli.id DESC
SQL,
                [
                    ...$params,
                    'playerId' => $playerId,
                    ...($puzzleIds === null ? [] : ['puzzleIds' => $puzzleIds]),
                ],
                $puzzleIds === null ? [] : ['puzzleIds' => ArrayParameterType::STRING],
            )
            ->fetchAllAssociative();
    }

    public function countByPlayerId(string $playerId): int
    {
        $shown = $this->secretPuzzlesOnLists->sqlOnListOf($playerId, 'wish_list_item.puzzle_id');
        $query = <<<SQL
SELECT COUNT(*) as item_count
FROM wish_list_item
WHERE player_id = :playerId{$shown}
SQL;

        $result = $this->database
            ->executeQuery($query, ['playerId' => $playerId])
            ->fetchOne();

        return is_numeric($result) ? (int) $result : 0;
    }

    public function isPuzzleInWishList(string $playerId, string $puzzleId): bool
    {
        $query = <<<SQL
SELECT COUNT(*) as count
FROM wish_list_item
WHERE player_id = :playerId AND puzzle_id = :puzzleId
SQL;

        $result = $this->database
            ->executeQuery($query, ['playerId' => $playerId, 'puzzleId' => $puzzleId])
            ->fetchOne();

        return is_numeric($result) && (int) $result > 0;
    }

    public function shouldRemoveOnCollectionAdd(string $playerId, string $puzzleId): bool
    {
        $query = <<<SQL
SELECT remove_on_collection_add
FROM wish_list_item
WHERE player_id = :playerId AND puzzle_id = :puzzleId
SQL;

        $result = $this->database
            ->executeQuery($query, ['playerId' => $playerId, 'puzzleId' => $puzzleId])
            ->fetchOne();

        return $result === true || $result === 1 || $result === '1' || $result === 't';
    }
}
