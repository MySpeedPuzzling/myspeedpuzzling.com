<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Service\ResetInterface;

final class PlayerBaselineCalculator implements ResetInterface
{
    public const int MINIMUM_SOLVE_COUNT = 5;
    private const float DECAY_PLATEAU_MONTHS = 3.0;
    private const float DECAY_HALF_LIFE_MONTHS = 13.5;
    private const int SCALING_EXPONENT_MIN_PLAYERS = 50;
    public const float SCALING_EXPONENT_DEFAULT = 1.3;

    /**
     * A qualifying first attempt packed into the preloaded cache: its seconds (32-bit signed) and its solve moment as
     * Postgres prints a timestamp(0) - 'YYYY-MM-DD HH:MM:SS'
     */
    private const string PACKED_SECONDS = 'l';
    private const int PACKED_DATE_LENGTH = 19;
    private const int PACKED_LENGTH = 4 + self::PACKED_DATE_LENGTH;

    /**
     * player => pieces count => the player's qualifying first attempts of that size, packed (PACKED_LENGTH bytes each)
     * in the statement's order - 23 bytes an attempt instead of a PHP array of two strings (with the cursor the step
     * went from 297-321 to ~100 MB resident on the production copy, ~300k attempts, 2026-10-27)
     *
     * @var array<string, array<int, string>>|null
     */
    private null|array $firstAttemptsCache = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Bulk-load all first-attempt solves in one statement, read through a server-side cursor (CursorRows).
     * Call before the per-player loop for O(1) lookups instead of O(players × pieceCounts) queries.
     *
     * In the order the statement has always given them (its window sorts by player and puzzle; the order says so
     * now): a player's attempts of a size in puzzle order - the weighted median sums their weights in that order.
     */
    public function preloadAllFirstAttempts(): void
    {
        [$sql, $params, $types] = $this->qualifyingFirstAttemptsQuery();
        $cache = [];

        $rows = CursorRows::iterate($this->connection, "
            SELECT player_id, pieces_count, seconds_to_solve, solve_date
            FROM ({$sql}) first_attempts
            ORDER BY player_id, puzzle_id
        ", $params, $types);

        foreach ($rows as $row) {
            /** @var array{player_id: string, pieces_count: int|string, seconds_to_solve: int|string, solve_date: string} $row */
            $playerId = $row['player_id'];
            $piecesCount = (int) $row['pieces_count'];

            if (strlen($row['solve_date']) !== self::PACKED_DATE_LENGTH) {
                throw new \LogicException(sprintf('A solve moment of %d characters: %s', strlen($row['solve_date']), $row['solve_date']));
            }

            $cache[$playerId][$piecesCount] ??= '';
            $cache[$playerId][$piecesCount] .= pack(self::PACKED_SECONDS, (int) $row['seconds_to_solve']) . $row['solve_date'];
        }

        $this->firstAttemptsCache = $cache;
    }

    /**
     * @return list<array{seconds_to_solve: int, solve_date: string}>
     */
    private static function unpackFirstAttempts(string $packed): array
    {
        $solves = [];

        for ($offset = 0, $length = strlen($packed); $offset < $length; $offset += self::PACKED_LENGTH) {
            /** @var array{1: int} $seconds */
            $seconds = unpack(self::PACKED_SECONDS, $packed, $offset);
            $solves[] = [
                'seconds_to_solve' => $seconds[1],
                'solve_date' => substr($packed, $offset + 4, self::PACKED_DATE_LENGTH),
            ];
        }

        return $solves;
    }

    /**
     * The qualifying first attempts - the one rule of what a baseline counts, shared by the baselines,
     * the pace history and the difficulty indices: per player and puzzle one solo solve with a time,
     * not suspicious, not unboxed; the earliest flagged first_attempt, else the oldest ("eldest as
     * proxy"), in the insights order (COALESCE(finished_at, tracked_at), tracked_at), the id breaking
     * an exact tie. Timestamps come as strings and as epoch seconds (`solved_ts`, `tracked_ts`).
     *
     * @param null|list<string> $playerIds only these players (null = everybody)
     * @param null|string $puzzleId only this puzzle
     * @param null|int $piecesCount only this piece count
     * @param bool $paceOrder ordered by player, piece count and the insights order - a pair's solves in a row
     * @return iterable<array{id: string, player_id: string, puzzle_id: string, pieces_count: int|string, seconds_to_solve: int|string, solve_date: string, tracked_at: string, solved_ts: float|int|string, tracked_ts: float|int|string}>
     */
    public function iterateQualifyingFirstAttempts(null|array $playerIds = null, null|string $puzzleId = null, null|int $piecesCount = null, bool $paceOrder = false): iterable
    {
        if ($playerIds === []) {
            return [];
        }

        [$sql, $params, $types] = $this->qualifyingFirstAttemptsStatement($playerIds, $puzzleId, $piecesCount, $paceOrder);

        /** @var iterable<array{id: string, player_id: string, puzzle_id: string, pieces_count: int|string, seconds_to_solve: int|string, solve_date: string, tracked_at: string, solved_ts: float|int|string, tracked_ts: float|int|string}> */
        return $this->connection->executeQuery($sql, $params, $types)->iterateAssociative();
    }

    /**
     * Every qualifying first attempt in the pace order through a server-side cursor (CursorRows), a chunk at a time - the
     * very rows of iterateQualifyingFirstAttempts(paceOrder: true) without the whole result in the client library next
     * to what is built from it (~300k rows, ~80 MB of resident memory): the batch's difficulty step and the daily fit.
     *
     * @return iterable<array{id: string, player_id: string, puzzle_id: string, pieces_count: int|string, seconds_to_solve: int|string, solve_date: string, tracked_at: string, solved_ts: float|int|string, tracked_ts: float|int|string}>
     */
    public function streamQualifyingFirstAttemptsInPaceOrder(): iterable
    {
        [$sql, $params, $types] = $this->qualifyingFirstAttemptsStatement(paceOrder: true);

        /** @var iterable<array{id: string, player_id: string, puzzle_id: string, pieces_count: int|string, seconds_to_solve: int|string, solve_date: string, tracked_at: string, solved_ts: float|int|string, tracked_ts: float|int|string}> */
        return CursorRows::iterate($this->connection, $sql, $params, $types);
    }

    /**
     * The statement iterateQualifyingFirstAttempts() runs - for a caller fetching it in chunks (a cursor).
     *
     * @param null|non-empty-list<string> $playerIds
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, ArrayParameterType>}
     */
    public function qualifyingFirstAttemptsStatement(null|array $playerIds = null, null|string $puzzleId = null, null|int $piecesCount = null, bool $paceOrder = false): array
    {
        [$sql, $params, $types] = $this->qualifyingFirstAttemptsQuery($playerIds, $puzzleId, $piecesCount);
        $order = $paceOrder ? 'ORDER BY player_id, pieces_count, solve_date, tracked_at, id' : '';

        return ["
            SELECT id, player_id, puzzle_id, pieces_count, seconds_to_solve, solve_date, tracked_at,
                EXTRACT(EPOCH FROM solve_date) AS solved_ts,
                EXTRACT(EPOCH FROM tracked_at) AS tracked_ts
            FROM ({$sql}) first_attempts
            {$order}
        ", $params, $types];
    }

    /**
     * The qualifying first attempts as a subquery (columns id, player_id, puzzle_id, pieces_count,
     * seconds_to_solve, solve_date, tracked_at) for statements that aggregate them.
     *
     * @param null|non-empty-list<string> $playerIds
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, ArrayParameterType>}
     */
    public function qualifyingFirstAttemptsQuery(null|array $playerIds = null, null|string $puzzleId = null, null|int $piecesCount = null): array
    {
        $conditions = '';
        $params = [];
        $types = [];

        if ($playerIds !== null) {
            $conditions .= ' AND pst.player_id IN (:playerIds)';
            $params['playerIds'] = $playerIds;
            $types['playerIds'] = ArrayParameterType::STRING;
        }

        if ($puzzleId !== null) {
            $conditions .= ' AND pst.puzzle_id = :puzzleId';
            $params['puzzleId'] = $puzzleId;
        }

        if ($piecesCount !== null) {
            $conditions .= ' AND p.pieces_count = :piecesCount';
            $params['piecesCount'] = $piecesCount;
        }

        return ["
            SELECT id, player_id, puzzle_id, pieces_count, seconds_to_solve, solve_date, tracked_at
            FROM (
                SELECT
                    pst.id,
                    pst.player_id,
                    pst.puzzle_id,
                    p.pieces_count,
                    pst.seconds_to_solve,
                    COALESCE(pst.finished_at, pst.tracked_at) AS solve_date,
                    pst.tracked_at,
                    ROW_NUMBER() OVER (
                        PARTITION BY pst.player_id, pst.puzzle_id
                        ORDER BY pst.first_attempt DESC, COALESCE(pst.finished_at, pst.tracked_at) ASC, pst.tracked_at ASC, pst.id ASC
                    ) AS rn
                FROM puzzle_solving_time pst
                JOIN puzzle p ON p.id = pst.puzzle_id
                WHERE pst.puzzling_type = 'solo'
                    AND pst.player_id IS NOT NULL
                    AND pst.suspicious = false
                    AND pst.seconds_to_solve IS NOT NULL
                    AND pst.unboxed = false
                    {$conditions}
            ) ranked
            WHERE rn = 1
        ", $params, $types];
    }

    /**
     * The one rule of what an unfinished result must be to become a censored first try, for a statement
     * `FROM puzzle_solving_time pst [JOIN …]` - a JOIN and a WHERE the caller may extend with `AND …`: solo, somebody's,
     * not suspicious, not unboxed, no time, pieces placed, and **a limit backed by its round** - linked to a round whose
     * limit is the one on the result. A result without a round, or with a limit its round does not have (a typed limit
     * kept on that one result), is never a bound: only a round's limit is the same for everyone in it. Shared by
     * censoredFirstAttemptsQuery(), PredictionReconstructor and the batch's puzzle list, so they never drift apart.
     */
    public static function censoredAttemptsJoinAndWhere(): string
    {
        return "
            JOIN competition_round censored_round ON censored_round.id = pst.competition_round_id
                AND censored_round.minutes_limit IS NOT NULL
                AND censored_round.minutes_limit * 60 = pst.time_limit_seconds
            WHERE pst.puzzling_type = 'solo'
                AND pst.player_id IS NOT NULL
                AND pst.suspicious = false
                AND pst.unboxed = false
                AND pst.seconds_to_solve IS NULL
                AND pst.pieces_placed IS NOT NULL
        ";
    }

    /**
     * The censored first tries - unfinished results (pieces placed when a round's time limit ran out, no time) with
     * their round's time limit (censoredAttemptsJoinAndWhere()), of players who have no timed qualifying solve of that puzzle (whose index the qualifying first
     * attempts give): per player and puzzle one, chosen like a first attempt (flagged first, then the oldest), solo,
     * somebody's, not suspicious, not unboxed. Only the puzzle difficulty reads them ("at least limit ÷ pace",
     * PuzzleDifficultyCalculator) - never the baselines, pace history or the prediction model's fit, which stay on
     * qualifyingFirstAttemptsQuery() alone; skill and rating see them only through the score they move
     * (docs/features/puzzle-intelligence/README.md "Unfinished results").
     *
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, ArrayParameterType>} columns id, player_id,
     *     puzzle_id, pieces_count, time_limit_seconds, solve_date, tracked_at
     */
    public function censoredFirstAttemptsQuery(null|string $puzzleId = null): array
    {
        $conditions = '';
        $params = [];

        if ($puzzleId !== null) {
            $conditions .= ' AND pst.puzzle_id = :censoredPuzzleId';
            $params['censoredPuzzleId'] = $puzzleId;
        }

        $censored = self::censoredAttemptsJoinAndWhere();

        return ["
            SELECT id, player_id, puzzle_id, pieces_count, time_limit_seconds, solve_date, tracked_at
            FROM (
                SELECT
                    pst.id,
                    pst.player_id,
                    pst.puzzle_id,
                    p.pieces_count,
                    pst.time_limit_seconds,
                    COALESCE(pst.finished_at, pst.tracked_at) AS solve_date,
                    pst.tracked_at,
                    ROW_NUMBER() OVER (
                        PARTITION BY pst.player_id, pst.puzzle_id
                        ORDER BY pst.first_attempt DESC, COALESCE(pst.finished_at, pst.tracked_at) ASC, pst.tracked_at ASC, pst.id ASC
                    ) AS rn
                FROM puzzle_solving_time pst
                JOIN puzzle p ON p.id = pst.puzzle_id
                {$censored}
                    AND NOT EXISTS (
                        SELECT 1
                        FROM puzzle_solving_time timed
                        WHERE timed.player_id = pst.player_id
                            AND timed.puzzle_id = pst.puzzle_id
                            AND timed.puzzling_type = 'solo'
                            AND timed.suspicious = false
                            AND timed.seconds_to_solve IS NOT NULL
                            AND timed.unboxed = false
                    )
                    {$conditions}
            ) ranked
            WHERE rn = 1
        ", $params, []];
    }

    /**
     * Every censored first try (censoredFirstAttemptsQuery()) with the moments as epoch seconds - the batch's
     * difficulty step; a few rows.
     *
     * @return iterable<array{id: string, player_id: string, puzzle_id: string, pieces_count: int|string, time_limit_seconds: int|string, solved_ts: float|int|string, tracked_ts: float|int|string}>
     */
    public function iterateCensoredFirstAttempts(): iterable
    {
        [$sql, $params, $types] = $this->censoredFirstAttemptsQuery();

        /** @var iterable<array{id: string, player_id: string, puzzle_id: string, pieces_count: int|string, time_limit_seconds: int|string, solved_ts: float|int|string, tracked_ts: float|int|string}> */
        return $this->connection->executeQuery("
            SELECT id, player_id, puzzle_id, pieces_count, time_limit_seconds,
                EXTRACT(EPOCH FROM solve_date) AS solved_ts,
                EXTRACT(EPOCH FROM tracked_at) AS tracked_ts
            FROM ({$sql}) censored
            ORDER BY puzzle_id, player_id
        ", $params, $types)->iterateAssociative();
    }

    public function clearPreloadedData(): void
    {
        $this->firstAttemptsCache = null;
    }

    public function reset(): void
    {
        $this->firstAttemptsCache = null;
    }

    /**
     * Compute a direct baseline for a player at a specific piece count.
     *
     * @return array{baseline_seconds: int, qualifying_count: int}|null
     */
    public function calculateForPlayer(string $playerId, int $piecesCount): null|array
    {
        $solves = $this->firstAttemptsCache !== null
            ? self::unpackFirstAttempts($this->firstAttemptsCache[$playerId][$piecesCount] ?? '')
            : $this->fetchFirstAttemptSolves($playerId, $piecesCount);

        if (count($solves) < self::MINIMUM_SOLVE_COUNT) {
            return null;
        }

        $baselineSeconds = $this->weightedBaselineSeconds(
            array_map(static fn (array $solve): array => [
                'seconds' => (int) $solve['seconds_to_solve'],
                'solved_at' => new \DateTimeImmutable($solve['solve_date']),
            ], $solves),
            $this->clock->now(),
        );

        return [
            'baseline_seconds' => $baselineSeconds,
            'qualifying_count' => count($solves),
        ];
    }

    /**
     * Direct baseline from first-attempt solves as seen at $now: weighted median, older solves
     * decaying after a plateau. Shared with PredictionReconstructor, which passes the moment of a
     * past solve as $now. Callers check MINIMUM_SOLVE_COUNT.
     *
     * @param non-empty-list<array{seconds: int, solved_at: \DateTimeImmutable}> $solves
     */
    public function weightedBaselineSeconds(array $solves, \DateTimeImmutable $now): int
    {
        $weightedSolves = [];

        foreach ($solves as $solve) {
            $ageInMonths = $this->calculateAgeInMonths($solve['solved_at'], $now);
            $effectiveAge = max(0.0, $ageInMonths - self::DECAY_PLATEAU_MONTHS);

            $weightedSolves[] = [
                'seconds' => $solve['seconds'],
                'weight' => exp(-$effectiveAge / self::DECAY_HALF_LIFE_MONTHS),
            ];
        }

        return $this->computeWeightedMedian($weightedSolves);
    }

    /**
     * Baseline for a piece count without a direct one: interpolated between the two direct
     * baselines around it, else extrapolated from the closest one with the scaling exponent.
     *
     * @param array<int, int> $directBaselines pieces_count => baseline_seconds, sorted by pieces count
     * @return null|array{baseline_seconds: int, baseline_type: 'interpolated'|'extrapolated'}
     */
    public function gapBaseline(int $targetPieces, array $directBaselines, float $scalingExponent): null|array
    {
        if ($directBaselines === []) {
            return null;
        }

        $lower = null;
        $upper = null;

        // Find bracketing baselines
        foreach (array_keys($directBaselines) as $pc) {
            if ($pc < $targetPieces) {
                $lower = $pc;
            }

            if ($pc > $targetPieces && $upper === null) {
                $upper = $pc;
            }
        }

        if ($lower !== null && $upper !== null) {
            return [
                'baseline_seconds' => $this->interpolateBaseline($targetPieces, $lower, $directBaselines[$lower], $upper, $directBaselines[$upper]),
                'baseline_type' => 'interpolated',
            ];
        }

        // Extrapolated: use closest baseline + scaling exponent
        $closestPc = $lower ?? $upper;

        if ($closestPc === null) {
            return null;
        }

        return [
            'baseline_seconds' => $this->extrapolateBaseline($targetPieces, $closestPc, $directBaselines[$closestPc], $scalingExponent),
            'baseline_type' => 'extrapolated',
        ];
    }

    /**
     * Compute the global scaling exponent from players with direct baselines at 3+ piece counts.
     * Uses log-linear regression: log(time) = log(a) + exponent × log(pieces).
     */
    public function computeScalingExponent(): float
    {
        /** @var list<array{player_id: string, pieces_count: int|string, baseline_seconds: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative("
            SELECT pb.player_id, pb.pieces_count, pb.baseline_seconds
            FROM player_baseline pb
            WHERE pb.baseline_type = 'direct'
            AND pb.player_id IN (
                SELECT player_id FROM player_baseline
                WHERE baseline_type = 'direct'
                GROUP BY player_id
                HAVING COUNT(DISTINCT pieces_count) >= 3
            )
            ORDER BY pb.player_id, pb.pieces_count
        ");

        if ($rows === []) {
            return self::SCALING_EXPONENT_DEFAULT;
        }

        // Group by player
        $playerBaselines = [];

        foreach ($rows as $row) {
            $playerBaselines[$row['player_id']][] = [
                'log_pieces' => log((int) $row['pieces_count']),
                'log_time' => log((int) $row['baseline_seconds']),
            ];
        }

        if (count($playerBaselines) < self::SCALING_EXPONENT_MIN_PLAYERS) {
            return self::SCALING_EXPONENT_DEFAULT;
        }

        // Collect all (log_pieces, log_time) points across all qualifying players
        $sumX = 0.0;
        $sumY = 0.0;
        $sumXX = 0.0;
        $sumXY = 0.0;
        $n = 0;

        foreach ($playerBaselines as $baselines) {
            foreach ($baselines as $point) {
                $sumX += $point['log_pieces'];
                $sumY += $point['log_time'];
                $sumXX += $point['log_pieces'] * $point['log_pieces'];
                $sumXY += $point['log_pieces'] * $point['log_time'];
                $n++;
            }
        }

        // Least squares slope: exponent = (n*sumXY - sumX*sumY) / (n*sumXX - sumX*sumX)
        $denominator = ($n * $sumXX) - ($sumX * $sumX);

        if (abs($denominator) < 1e-10) {
            return self::SCALING_EXPONENT_DEFAULT;
        }

        $exponent = (($n * $sumXY) - ($sumX * $sumY)) / $denominator;

        // Sanity check: exponent should be between 0.5 and 3.0
        if ($exponent < 0.5 || $exponent > 3.0) {
            return self::SCALING_EXPONENT_DEFAULT;
        }

        return round($exponent, 4);
    }

    /**
     * Find all player × piece count combinations that need interpolated/extrapolated baselines.
     * Returns players who solved puzzles at piece counts where they don't have a direct baseline.
     *
     * @return list<array{player_id: string, pieces_count: int}>
     */
    public function findBaselineGaps(): array
    {
        /** @var list<array{player_id: string, pieces_count: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative("
            SELECT DISTINCT pst.player_id, p.pieces_count
            FROM puzzle_solving_time pst
            JOIN puzzle p ON p.id = pst.puzzle_id
            WHERE pst.puzzling_type = 'solo'
                AND pst.player_id IS NOT NULL
                AND pst.suspicious = false
                AND pst.seconds_to_solve IS NOT NULL
                AND pst.unboxed = false
                AND NOT EXISTS (
                    SELECT 1 FROM player_baseline pb
                    WHERE pb.player_id = pst.player_id
                        AND pb.pieces_count = p.pieces_count
                        AND pb.baseline_type = 'direct'
                )
        ");

        return array_map(static fn (array $row): array => [
            'player_id' => $row['player_id'],
            'pieces_count' => (int) $row['pieces_count'],
        ], $rows);
    }

    /**
     * Get all direct baselines for a specific player.
     *
     * @return array<int, int> Map of pieces_count => baseline_seconds
     */
    public function getDirectBaselinesForPlayer(string $playerId): array
    {
        /** @var list<array{pieces_count: int|string, baseline_seconds: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative("
            SELECT pieces_count, baseline_seconds
            FROM player_baseline
            WHERE player_id = :playerId AND baseline_type = 'direct'
            ORDER BY pieces_count
        ", ['playerId' => $playerId]);

        $result = [];

        foreach ($rows as $row) {
            $result[(int) $row['pieces_count']] = (int) $row['baseline_seconds'];
        }

        return $result;
    }

    /**
     * Compute an interpolated baseline using log-space interpolation between two bracketing baselines.
     */
    public function interpolateBaseline(int $targetPieces, int $lowPieces, int $lowBaseline, int $highPieces, int $highBaseline): int
    {
        $logTarget = log($targetPieces);
        $logLow = log($lowPieces);
        $logHigh = log($highPieces);
        $logBaselineLow = log($lowBaseline);
        $logBaselineHigh = log($highBaseline);

        $logBaseline = $logBaselineLow + ($logTarget - $logLow) / ($logHigh - $logLow) * ($logBaselineHigh - $logBaselineLow);

        return (int) round(exp($logBaseline));
    }

    /**
     * Compute an extrapolated baseline using the global scaling exponent.
     */
    public function extrapolateBaseline(int $targetPieces, int $knownPieces, int $knownBaseline, float $scalingExponent): int
    {
        $baseline = $knownBaseline * (($targetPieces / $knownPieces) ** $scalingExponent);

        return (int) round($baseline);
    }

    /**
     * Fetch first-attempt solo solves for a player and piece count.
     * Uses the "eldest as proxy" rule.
     *
     * @return list<array{seconds_to_solve: int|string, solve_date: string}>
     */
    private function fetchFirstAttemptSolves(string $playerId, int $piecesCount): array
    {
        $solves = [];

        foreach ($this->iterateQualifyingFirstAttempts([$playerId], piecesCount: $piecesCount) as $row) {
            $solves[] = [
                'seconds_to_solve' => $row['seconds_to_solve'],
                'solve_date' => $row['solve_date'],
            ];
        }

        return $solves;
    }

    /**
     * @param list<array{seconds: int, weight: float}> $weightedSolves
     */
    private function computeWeightedMedian(array $weightedSolves): int
    {
        usort($weightedSolves, static fn (array $a, array $b): int => $a['seconds'] <=> $b['seconds']);

        $totalWeight = array_sum(array_column($weightedSolves, 'weight'));
        $halfWeight = $totalWeight / 2.0;

        $cumulativeWeight = 0.0;

        foreach ($weightedSolves as $solve) {
            $cumulativeWeight += $solve['weight'];

            if ($cumulativeWeight >= $halfWeight) {
                return $solve['seconds'];
            }
        }

        $lastKey = array_key_last($weightedSolves);
        assert($lastKey !== null);

        return $weightedSolves[$lastKey]['seconds'];
    }

    private function calculateAgeInMonths(\DateTimeImmutable $from, \DateTimeImmutable $to): float
    {
        $diff = $from->diff($to);

        return ($diff->y * 12) + $diff->m + ($diff->d / 30.0);
    }
}
