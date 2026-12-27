<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\ProfileCardFacts;
use SpeedPuzzling\Web\Results\ProfileNumbers;
use SpeedPuzzling\Web\Results\ProfileSize;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Value\PiecesRange;

/**
 * How many results a player has, at which sizes, and their times there (docs/features/player-profile.md) - read fresh, in
 * one statement. It counts the rows the results page lists (GetPlayerSolvedPuzzles::soloByPlayerId(), groupByPlayerId()): the
 * numbers on the profile lead there. ProfileNumbersTest holds the two together.
 *
 * - A result without a time, an unfinished one and one waiting for verification are counted: the list has them. Only a time
 *   that counts makes "usually" and "fastest".
 * - "Usually" is the median of all solo times of the size, as on the profile's link preview and in the partner finder.
 */
readonly final class GetProfileNumbers
{
    private const array CATEGORIES = ['solo' => 'solo', 'duo' => 'duo', 'team' => 'group'];

    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
    ) {
    }

    public function of(string $playerId): ProfileNumbers
    {
        $size = PiecesRange::sqlClassOf('puzzle.pieces_count');
        $notHidden = $this->hiddenPlayers->sqlExclude('puzzle_solving_time.player_id');
        $teamNotHidden = $this->hiddenPlayers->sqlExcludeTeam('puzzle_solving_time.team');

        /** @var list<array{puzzling_type: 'solo'|'duo'|'team', pieces: null|int, people: int, results: int, timed: int, fastest: null|int, usual: null|int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
WITH listed AS (
    SELECT
        puzzle_solving_time.puzzling_type,
        {$size} AS pieces,
        NULL::uuid AS people,
        CASE WHEN puzzle_solving_time.suspicious = false THEN puzzle_solving_time.seconds_to_solve END AS seconds
    FROM puzzle_solving_time
    INNER JOIN puzzle ON puzzle.id = puzzle_solving_time.puzzle_id AND puzzle.manufacturer_id IS NOT NULL
    WHERE puzzle_solving_time.player_id = :playerId
        AND puzzle_solving_time.puzzling_type = 'solo'
        {$notHidden}
    UNION ALL
    SELECT
        puzzle_solving_time.puzzling_type,
        {$size} AS pieces,
        puzzle_solving_time.puzzling_team_id AS people,
        NULL AS seconds
    FROM puzzle_solving_time
    INNER JOIN puzzle ON puzzle.id = puzzle_solving_time.puzzle_id AND puzzle.manufacturer_id IS NOT NULL
    WHERE (puzzle_solving_time.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
        AND puzzle_solving_time.puzzling_type IN ('duo', 'team')
        {$teamNotHidden}
)
SELECT
    puzzling_type,
    pieces,
    COUNT(DISTINCT people) AS people,
    COUNT(*) AS results,
    COUNT(seconds) AS timed,
    MIN(seconds) AS fastest,
    ROUND(PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY seconds))::int AS usual
FROM listed
GROUP BY GROUPING SETS ((puzzling_type, pieces), (puzzling_type))
SQL, ['playerId' => $playerId]);

        $sizes = [];
        $people = [];

        foreach ($rows as $row) {
            // The row of the whole kind: the same pair at two sizes is one pair
            if ($row['pieces'] === null) {
                $people[$row['puzzling_type']] = $row['people'];

                continue;
            }

            $sizes[] = new ProfileSize(
                category: self::CATEGORIES[$row['puzzling_type']],
                pieces: $row['pieces'],
                results: $row['results'],
                timed: $row['timed'],
                usual: $row['timed'] > ProfileCardFacts::MEDIAN_NEEDS_MORE_THAN && $row['usual'] !== null ? (int) $row['usual'] : null,
                fastest: $row['fastest'],
            );
        }

        return new ProfileNumbers($sizes, pairs: $people['duo'] ?? 0, teams: $people['team'] ?? 0);
    }
}
