<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\HomeFeed\FeedViewerSets;
use SpeedPuzzling\Web\Services\HiddenPlayers;

/**
 * The viewer's own lists for Home's ranking (docs/features/home-feed/ranking.md "R · you"), one statement on a signed-in
 * All page: the puzzles they solved (tracked or as a member of a pair/team) with their best solo time and piece count,
 * the people they puzzled with (not hidden from them - a blocked partner gives no boost), their wishlist and their
 * collection. Only the viewer's own data; nothing here is shown except their own best time ("You: 41:12").
 */
readonly final class GetFeedViewerSets
{
    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
    ) {
    }

    public function forViewer(string $viewerId): FeedViewerSets
    {
        if (Uuid::isValid($viewerId) === false) {
            return new FeedViewerSets();
        }

        $partner = "CAST(NULLIF(slot.puzzler ->> 'player_id', '') AS UUID)";

        $sql = <<<SQL
WITH mine AS MATERIALIZED (
    SELECT t.puzzle_id, t.player_id, t.puzzling_type, t.seconds_to_solve, t.suspicious, t.pieces_placed, t.team
    FROM puzzle_solving_time t
    WHERE t.player_id = :viewerId
    UNION ALL
    SELECT t.puzzle_id, t.player_id, t.puzzling_type, NULL, t.suspicious, t.pieces_placed, t.team
    FROM puzzle_solving_time t
    WHERE t.team IS NOT NULL
        AND (t.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:viewerId AS TEXT)))
        AND t.player_id IS DISTINCT FROM CAST(:viewerId AS UUID)
)
SELECT 'solved' AS kind, CAST(mine.puzzle_id AS TEXT) AS id,
    MIN(mine.seconds_to_solve) FILTER (
        WHERE mine.player_id = :viewerId AND mine.puzzling_type = 'solo' AND mine.suspicious = false AND mine.pieces_placed IS NULL
    ) AS seconds,
    MIN(z.pieces_count) AS pieces
FROM mine
JOIN puzzle z ON z.id = mine.puzzle_id
GROUP BY mine.puzzle_id
UNION ALL
SELECT DISTINCT 'partner', CAST({$partner} AS TEXT), CAST(NULL AS INT), CAST(NULL AS INT)
FROM mine, json_array_elements(mine.team -> 'puzzlers') AS slot(puzzler)
WHERE mine.team IS NOT NULL
    AND {$partner} IS NOT NULL
    AND {$partner} <> CAST(:viewerId AS UUID)
    {$this->hiddenPlayers->sqlExclude($partner)}
UNION ALL
SELECT DISTINCT 'wish', CAST(w.puzzle_id AS TEXT), CAST(NULL AS INT), CAST(NULL AS INT) FROM wish_list_item w WHERE w.player_id = :viewerId
UNION ALL
SELECT DISTINCT 'owned', CAST(ci.puzzle_id AS TEXT), CAST(NULL AS INT), CAST(NULL AS INT) FROM collection_item ci WHERE ci.player_id = :viewerId
SQL;

        /** @var list<array{kind: string, id: null|string, seconds: null|int|string, pieces: null|int|string}> $rows */
        $rows = $this->database->executeQuery($sql, ['viewerId' => strtolower($viewerId)])->fetchAllAssociative();

        $solved = [];
        $partners = [];
        $wishlist = [];
        $owned = [];
        $pieces = [];

        foreach ($rows as $row) {
            if ($row['id'] === null) {
                continue;
            }

            $id = strtolower($row['id']);

            match ($row['kind']) {
                'solved' => $solved[$id] = $row['seconds'] !== null ? (int) $row['seconds'] : null,
                'partner' => $partners[$id] = true,
                'wish' => $wishlist[$id] = true,
                default => $owned[$id] = true,
            };

            if ($row['kind'] === 'solved' && $row['pieces'] !== null) {
                $pieces[] = (int) $row['pieces'];
            }
        }

        sort($pieces);
        $count = count($pieces);

        return new FeedViewerSets(
            solved: $solved,
            partners: $partners,
            wishlist: $wishlist,
            owned: $owned,
            // p10 … p90 of the piece counts they solved
            piecesFrom: $count > 0 ? $pieces[(int) floor($count * 0.1)] : null,
            piecesTo: $count > 0 ? $pieces[max(0, (int) ceil($count * 0.9) - 1)] : null,
        );
    }
}
