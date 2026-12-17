<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Results\MyData\MyCollectionTotals;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;

/**
 * The totals of My data's Puzzles tab (docs/features/collections/home-collection/README.md "Owner tools"): the
 * player's own puzzles - all, or one collection (Collection::SYSTEM_ID = the main one) - each puzzle once; solved =
 * the player's own solve of it, alone or in a pair / team (CountsAsSolve - an unfinished result is none; a suspicious
 * or imported result is still the player's own); and the unsolved pile by brand and by pieces. One statement.
 *
 * Owner-only: called for the signed-in player by MyDataController.
 */
readonly final class GetMyCollectionTotals
{
    public const int TOP_BRANDS = 5;

    public function __construct(
        private Connection $database,
    ) {
    }

    public function ofPlayer(string $playerId, null|string $collectionId): MyCollectionTotals
    {
        if (Uuid::isValid($playerId) === false) {
            return new MyCollectionTotals(0, 0, 0, 0);
        }

        $parameters = ['playerId' => $playerId, 'topBrands' => self::TOP_BRANDS];
        // All = the puzzles the player owns; one collection picked by name = what is in it, whatever its type
        $collectionCondition = 'AND ' . OwnedCollectionItem::condition('ci');

        if ($collectionId === Collection::SYSTEM_ID) {
            $collectionCondition = 'AND ci.collection_id IS NULL';
        } elseif ($collectionId !== null && Uuid::isValid($collectionId)) {
            $collectionCondition = 'AND ci.collection_id = :collectionId';
            $parameters['collectionId'] = $collectionId;
        }

        $countsAsSolve = CountsAsSolve::condition('pst');
        $bands = [];

        foreach (MyCollectionTotals::BANDS as $key => [$from, $to]) {
            $bands[] = $to === null
                ? "WHEN p.pieces_count >= {$from} THEN '{$key}'"
                : "WHEN p.pieces_count BETWEEN {$from} AND {$to} THEN '{$key}'";
        }

        $bandCase = 'CASE ' . implode(' ', $bands) . ' END';

        // `owned`: each puzzle once. `solved`: only the owned puzzles are looked up - the team's containment test uses
        // custom_pst_team_puzzlers_gin, the player's own rows the player index
        $query = <<<SQL
WITH owned AS (
    SELECT ci.puzzle_id, MAX(ci.copies) AS copies
    FROM collection_item ci
    WHERE ci.player_id = :playerId {$collectionCondition}
    GROUP BY ci.puzzle_id
),
solved AS (
    SELECT DISTINCT pst.puzzle_id
    FROM puzzle_solving_time pst
    WHERE pst.puzzle_id IN (SELECT puzzle_id FROM owned)
        AND (pst.player_id = :playerId OR (pst.team IS NOT NULL AND (pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))))
        AND {$countsAsSolve}
),
pile AS (
    SELECT p.id, p.pieces_count, m.name AS brand
    FROM owned
    INNER JOIN puzzle p ON p.id = owned.puzzle_id
    LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
    WHERE owned.puzzle_id NOT IN (SELECT puzzle_id FROM solved)
)
SELECT 'total' AS kind, NULL AS label, COUNT(*) AS puzzles, COALESCE(SUM(owned.copies), 0) AS copies,
    COALESCE(SUM(p.pieces_count * owned.copies), 0) AS pieces, (SELECT COUNT(*) FROM solved) AS solved
FROM owned
INNER JOIN puzzle p ON p.id = owned.puzzle_id
UNION ALL
(SELECT 'brand', brand, COUNT(*), 0, 0, 0 FROM pile WHERE brand IS NOT NULL GROUP BY brand ORDER BY COUNT(*) DESC, brand LIMIT :topBrands)
UNION ALL
SELECT 'band', {$bandCase}, COUNT(*), 0, 0, 0 FROM pile p GROUP BY 2
SQL;

        /** @var list<array{kind: string, label: null|string, puzzles: int|string, copies: int|string, pieces: int|string, solved: int|string}> $rows */
        $rows = $this->database->executeQuery($query, $parameters)->fetchAllAssociative();

        $total = null;
        $brands = [];
        $bandCounts = array_fill_keys(array_keys(MyCollectionTotals::BANDS), 0);

        foreach ($rows as $row) {
            if ($row['kind'] === 'total') {
                $total = $row;
            } elseif ($row['kind'] === 'brand' && $row['label'] !== null) {
                $brands[] = ['name' => $row['label'], 'puzzles' => (int) $row['puzzles']];
            } elseif ($row['kind'] === 'band' && $row['label'] !== null) {
                $bandCounts[$row['label']] = (int) $row['puzzles'];
            }
        }

        if ($total === null) {
            return new MyCollectionTotals(0, 0, 0, 0);
        }

        return new MyCollectionTotals(
            puzzles: (int) $total['puzzles'],
            copies: (int) $total['copies'],
            pieces: (int) $total['pieces'],
            solved: (int) $total['solved'],
            unsolvedBrands: $brands,
            unsolvedPieces: $bandCounts,
        );
    }
}
