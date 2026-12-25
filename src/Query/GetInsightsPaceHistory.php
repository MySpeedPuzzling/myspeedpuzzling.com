<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\Insights\InsightsPuzzleRef;
use SpeedPuzzling\Web\Results\Insights\PaceHistoryRow;
use SpeedPuzzling\Web\Results\Insights\PacePoint;
use SpeedPuzzling\Web\Results\Insights\QualifyingFirstTry;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerBaselineCalculator;

/**
 * The player's own pace history with the solve and puzzle behind every row (improvement curve, forecast) - one
 * statement over the (player_id, pieces_count, valid_from, valid_from_tracked_at) index.
 */
readonly final class GetInsightsPaceHistory
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private PlayerBaselineCalculator $baselineCalculator,
    ) {
    }

    /**
     * @return list<PaceHistoryRow> by piece count, then in time order
     */
    public function forPlayer(string $playerId, null|int $piecesCount = null): array
    {
        $puzzleColumns = InsightsPuzzleRef::sqlColumns();
        $piecesCondition = $piecesCount !== null ? 'AND h.pieces_count = :piecesCount' : '';

        $query = <<<SQL
SELECT
    h.pieces_count AS pace_pieces_count,
    h.valid_from,
    h.baseline_seconds,
    h.qualifying_count,
    h.step,
    h.time_id,
    pst.seconds_to_solve,
    {$puzzleColumns}
FROM player_pace_history h
JOIN puzzle_solving_time pst ON pst.id = h.time_id
JOIN puzzle p ON p.id = pst.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
WHERE h.player_id = :playerId
    AND pst.suspicious = false
    {$piecesCondition}
ORDER BY h.pieces_count, h.valid_from, h.valid_from_tracked_at, h.qualifying_count
SQL;

        $parameters = ['playerId' => $playerId, 'now' => $this->clock->now()->format('Y-m-d H:i:s')];

        if ($piecesCount !== null) {
            $parameters['piecesCount'] = $piecesCount;
        }

        /** @var list<array{pace_pieces_count: int|string, valid_from: string, baseline_seconds: int|string, qualifying_count: int|string, step: null|float|string, time_id: string, seconds_to_solve: null|int|string, puzzle_id: string, puzzle_name: string, puzzle_image: null|string, image_ratio: null|float|string, brand_name: null|string, pieces_count: int|string, puzzle_secret: bool|int|string}> $rows */
        $rows = $this->database->fetchAllAssociative($query, $parameters);

        return array_map(static fn (array $row): PaceHistoryRow => new PaceHistoryRow(
            piecesCount: (int) $row['pace_pieces_count'],
            validFrom: new DateTimeImmutable($row['valid_from']),
            baselineSeconds: (int) $row['baseline_seconds'],
            qualifyingCount: (int) $row['qualifying_count'],
            step: $row['step'] !== null ? (float) $row['step'] : null,
            timeId: $row['time_id'],
            solveSeconds: (int) $row['seconds_to_solve'],
            puzzle: InsightsPuzzleRef::fromRow($row),
        ), $rows);
    }

    /**
     * Only the paces at one piece count, no puzzle (the forecast's milestones) - an index range; a row whose solve was
     * flagged suspicious since the last batch run is left out, like in forPlayer().
     *
     * @return list<PacePoint> in time order
     */
    public function pacePoints(string $playerId, int $piecesCount): array
    {
        /** @var list<array{valid_from: string, qualifying_count: int|string, baseline_seconds: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            'SELECT h.valid_from, h.qualifying_count, h.baseline_seconds
            FROM player_pace_history h
            JOIN puzzle_solving_time pst ON pst.id = h.time_id
            WHERE h.player_id = :playerId
                AND h.pieces_count = :piecesCount
                AND pst.suspicious = false
            ORDER BY h.valid_from, h.valid_from_tracked_at, h.qualifying_count',
            ['playerId' => $playerId, 'piecesCount' => $piecesCount],
        );

        return array_map(static fn (array $row): PacePoint => new PacePoint(
            date: new DateTimeImmutable($row['valid_from']),
            firstTries: (int) $row['qualifying_count'],
            paceSeconds: (int) $row['baseline_seconds'],
        ), $rows);
    }

    /**
     * The player's qualifying first attempts (the pace history's own rule, PlayerBaselineCalculator) with their puzzle's
     * difficulty score, per piece count in solve order - the improvement curve's "on an average puzzle" line. One
     * statement, player first (custom_pst_player_puzzle_type).
     *
     * @return list<QualifyingFirstTry> by piece count, then in solve order (solve moment, logging moment, id)
     */
    public function qualifyingFirstTries(string $playerId): array
    {
        [$firstAttempts, $parameters, $types] = $this->baselineCalculator->qualifyingFirstAttemptsQuery([$playerId]);

        /** @var list<array{pieces_count: int|string, seconds_to_solve: int|string, solve_date: string, difficulty_score: null|float|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            "SELECT first_attempts.pieces_count, first_attempts.seconds_to_solve, first_attempts.solve_date, pd.difficulty_score
            FROM ({$firstAttempts}) first_attempts
            LEFT JOIN puzzle_difficulty pd ON pd.puzzle_id = first_attempts.puzzle_id
            ORDER BY first_attempts.pieces_count, first_attempts.solve_date, first_attempts.tracked_at, first_attempts.id",
            $parameters,
            $types,
        );

        return array_map(static fn (array $row): QualifyingFirstTry => new QualifyingFirstTry(
            piecesCount: (int) $row['pieces_count'],
            solvedAt: new DateTimeImmutable($row['solve_date']),
            seconds: (int) $row['seconds_to_solve'],
            difficultyScore: $row['difficulty_score'] !== null ? (float) $row['difficulty_score'] : null,
        ), $rows);
    }
}
