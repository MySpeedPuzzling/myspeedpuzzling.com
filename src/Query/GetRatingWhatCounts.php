<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\RatingWhatCounts;
use SpeedPuzzling\Web\Results\RatingWhatCountsEntry;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;
use SpeedPuzzling\Web\Value\RatingPortfolio;

/**
 * "What counts" on the rating card (docs/features/msp-rating-history.md "What counts"): the entries of a player's MSP
 * Rating that the rating averages (player_rating_entry.in_top, as the last batch scored them), strongest first, and
 * how many count per portfolio. A secret puzzle's entry counts but is not listed. Only for a card that exists - the
 * card's controller has already left out private, opted-out, blocked and unrated players. One statement.
 */
readonly final class GetRatingWhatCounts
{
    public const int LISTED = 10;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function forPlayer(string $playerId, int $piecesCount): RatingWhatCounts
    {
        $notSecret = PuzzleSecrecy::sqlNotSecret('pz');

        $query = <<<SQL
WITH counted AS (
    SELECT e.puzzle_id, e.portfolio, e.seconds, e.solved_at, e.percentile, e.difficulty_weight, e.points
    FROM player_rating_entry e
    WHERE e.player_id = :playerId
        AND e.pieces_count = :piecesCount
        AND e.in_top = true
),
totals AS (
    SELECT
        COUNT(*) FILTER (WHERE portfolio = :firstAttempt) AS first_attempts,
        COUNT(*) FILTER (WHERE portfolio = :bestTime) AS best_times,
        COUNT(DISTINCT puzzle_id) AS puzzles
    FROM counted
)
SELECT
    totals.first_attempts,
    totals.best_times,
    totals.puzzles,
    listed.puzzle_id,
    listed.puzzle_name,
    listed.puzzle_image,
    listed.puzzle_image_ratio,
    listed.brand_name,
    listed.portfolio,
    listed.seconds,
    listed.solved_at,
    listed.percentile,
    listed.difficulty_weight
FROM totals
LEFT JOIN LATERAL (
    SELECT c.puzzle_id, pz.name AS puzzle_name,
        CASE WHEN pz.hide_image_until IS NOT NULL AND pz.hide_image_until > :now::timestamp THEN NULL ELSE pz.image END AS puzzle_image,
        CASE WHEN pz.hide_image_until IS NOT NULL AND pz.hide_image_until > :now::timestamp THEN NULL ELSE pz.image_ratio END AS puzzle_image_ratio,
        m.name AS brand_name, c.portfolio, c.seconds,
        c.solved_at, c.percentile, c.difficulty_weight, c.points
    FROM counted c
    INNER JOIN puzzle pz ON pz.id = c.puzzle_id
    LEFT JOIN manufacturer m ON m.id = pz.manufacturer_id
    WHERE {$notSecret}
    ORDER BY c.points DESC, c.puzzle_id, c.portfolio
    LIMIT :listed
) listed ON true
ORDER BY listed.points DESC, listed.puzzle_id, listed.portfolio
SQL;

        /** @var list<array{first_attempts: int|string, best_times: int|string, puzzles: int|string, puzzle_id: null|string, puzzle_name: null|string, puzzle_image: null|string, puzzle_image_ratio: null|float|string, brand_name: null|string, portfolio: null|string, seconds: null|int|string, solved_at: null|string, percentile: null|float|string, difficulty_weight: null|float|string}> $rows */
        $rows = $this->database->fetchAllAssociative($query, [
            'playerId' => $playerId,
            'piecesCount' => $piecesCount,
            'firstAttempt' => RatingPortfolio::FirstAttempt->value,
            'bestTime' => RatingPortfolio::BestTime->value,
            'listed' => self::LISTED,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        $entries = [];

        foreach ($rows as $row) {
            if ($row['puzzle_id'] === null || $row['puzzle_name'] === null || $row['portfolio'] === null || $row['seconds'] === null || $row['solved_at'] === null || $row['percentile'] === null || $row['difficulty_weight'] === null) {
                continue;
            }

            $entries[] = new RatingWhatCountsEntry(
                puzzleId: $row['puzzle_id'],
                puzzleName: $row['puzzle_name'],
                piecesCount: $piecesCount,
                puzzleImage: $row['puzzle_image'],
                brandName: $row['brand_name'],
                portfolio: RatingPortfolio::from($row['portfolio']),
                seconds: (int) $row['seconds'],
                solvedAt: new DateTimeImmutable($row['solved_at']),
                percentile: (float) $row['percentile'],
                difficultyWeight: (float) $row['difficulty_weight'],
                puzzleImageRatio: $row['puzzle_image_ratio'] === null ? null : (float) $row['puzzle_image_ratio'],
            );
        }

        return new RatingWhatCounts(
            entries: $entries,
            firstAttemptsCounting: (int) ($rows[0]['first_attempts'] ?? 0),
            bestTimesCounting: (int) ($rows[0]['best_times'] ?? 0),
            puzzlesCounting: (int) ($rows[0]['puzzles'] ?? 0),
        );
    }
}
