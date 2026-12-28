<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\TimesOnListedPuzzle;
use SpeedPuzzling\Web\Value\PuzzleCardLines;

/**
 * The viewer's own times on the puzzles of a list of other people's results, one statement for the whole list: "My time" beside
 * theirs, and how high the viewer's box on the puzzle's card is (docs/features/puzzle-card.md "What a list says") - also for
 * times together, unboxed and waiting for verification. Recent activity asks again at every refresh of a minute.
 */
readonly final class GetTimesOnListedPuzzles
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     *
     * @return array<string, TimesOnListedPuzzle> by puzzle id, of the puzzles the player has a time on
     */
    public function ofPlayer(string $playerId, array $puzzleIds): array
    {
        if ($puzzleIds === []) {
            return [];
        }

        $kindOfTime = PuzzleCardLines::sqlKindOfTime('pst');
        $pictureIsSecret = PuzzleCardLines::sqlPictureIsSecret('pst.puzzle_id');
        // A puzzle without a brand is in no ranking, so it has no best time beside others' either
        $query = <<<SQL
SELECT pst.puzzle_id, {$kindOfTime} AS kind, MIN(pst.seconds_to_solve) AS best_time, p.manufacturer_id IS NOT NULL AS is_ranked, {$pictureIsSecret} AS picture_is_secret
FROM puzzle_solving_time pst
INNER JOIN puzzle p ON p.id = pst.puzzle_id
WHERE pst.puzzle_id IN (:puzzleIds)
    AND pst.seconds_to_solve IS NOT NULL
    AND (
        pst.player_id = :playerId
        OR (pst.team IS NOT NULL AND (pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID))))
    )
GROUP BY pst.puzzle_id, kind, is_ranked, picture_is_secret
SQL;

        /** @var list<array{puzzle_id: string, kind: string, best_time: int|string, is_ranked: bool, picture_is_secret: bool}> $rows */
        $rows = $this->database->executeQuery(
            $query,
            ['playerId' => $playerId, 'puzzleIds' => $puzzleIds, 'now' => $this->clock->now()->format('Y-m-d H:i:s')],
            ['puzzleIds' => ArrayParameterType::STRING],
        )->fetchAllAssociative();
        $kinds = $secret = $bestSolo = $times = [];

        foreach ($rows as $row) {
            $kinds[$row['puzzle_id']][$row['kind']] = true;
            $secret[$row['puzzle_id']] = $row['picture_is_secret'];

            if ($row['is_ranked'] && $row['kind'] === PuzzleCardLines::SOLO) {
                $bestSolo[$row['puzzle_id']] = (int) $row['best_time'];
            }
        }

        foreach ($kinds as $puzzleId => $kindsOnIt) {
            $times[$puzzleId] = new TimesOnListedPuzzle($bestSolo[$puzzleId] ?? null, PuzzleCardLines::of($kindsOnIt, $secret[$puzzleId]));
        }

        return $times;
    }
}
