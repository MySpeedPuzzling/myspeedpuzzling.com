<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\HomeFeed\FeedViewerSets;
use SpeedPuzzling\Web\Value\PuzzleCardLines;

/**
 * The viewer's own times for Home, shown to the viewer alone, one statement on a signed-in page of every chip but Market:
 * - the best solo time per puzzle, "You: 41:12" (docs/features/home-feed/ranking.md);
 * - how high their box on the puzzle's card is (docs/features/puzzle-card.md "On Home"), so also times together and ones that
 *   wait for verification. A page needs a few of them only, but their puzzles are not known before the cards are planned.
 *   Measured: under 10 ms for the heaviest accounts.
 */
readonly final class GetFeedViewerSets
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function forViewer(string $viewerId): FeedViewerSets
    {
        if (Uuid::isValid($viewerId) === false) {
            return new FeedViewerSets();
        }

        $kindOfTime = PuzzleCardLines::sqlKindOfTime('t');
        $pictureIsSecret = PuzzleCardLines::sqlPictureIsSecret('t.puzzle_id');
        // Team membership is a jsonb containment test so it can use custom_pst_team_puzzlers_gin (GetUserPuzzleStatuses)
        $query = <<<SQL
SELECT
    CAST(t.puzzle_id AS TEXT) AS puzzle_id,
    MIN(t.seconds_to_solve) FILTER (
        WHERE t.player_id = :viewerId AND t.puzzling_type = 'solo' AND t.suspicious = false AND t.pieces_placed IS NULL
    ) AS best_seconds,
    STRING_AGG(DISTINCT {$kindOfTime}, ',') AS kinds,
    {$pictureIsSecret} AS picture_is_secret
FROM puzzle_solving_time t
WHERE t.seconds_to_solve IS NOT NULL
    AND (
        t.player_id = :viewerId
        OR (t.team IS NOT NULL AND (t.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:viewerId AS UUID))))
    )
GROUP BY t.puzzle_id
SQL;

        /** @var list<array{puzzle_id: string, best_seconds: null|int|string, kinds: string, picture_is_secret: bool}> $rows */
        $rows = $this->database->executeQuery(
            $query,
            ['viewerId' => strtolower($viewerId), 'now' => $this->clock->now()->format('Y-m-d H:i:s')],
        )->fetchAllAssociative();
        $best = $lines = [];

        foreach ($rows as $row) {
            if ($row['best_seconds'] !== null) {
                $best[$row['puzzle_id']] = (int) $row['best_seconds'];
            }

            $lines[$row['puzzle_id']] = PuzzleCardLines::of(array_fill_keys(explode(',', $row['kinds']), true), $row['picture_is_secret']);
        }

        return new FeedViewerSets($best, $lines);
    }
}
