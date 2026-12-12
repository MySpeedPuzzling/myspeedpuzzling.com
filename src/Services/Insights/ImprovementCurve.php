<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Insights;

use SpeedPuzzling\Web\Query\GetInsightsPaceHistory;
use SpeedPuzzling\Web\Results\Insights\ImprovementCurveResult;
use SpeedPuzzling\Web\Results\Insights\ImprovementCurveSize;
use SpeedPuzzling\Web\Results\Insights\PaceHistoryRow;
use SpeedPuzzling\Web\Results\Insights\PaceJump;
use SpeedPuzzling\Web\Results\Insights\PacePlateau;
use SpeedPuzzling\Web\Results\Insights\PacePoint;
use SpeedPuzzling\Web\Results\Insights\QualifyingFirstTry;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerBaselineCalculator;
use SpeedPuzzling\Web\Results\Insights\TypicalPacePoint;

/**
 * "Am I getting better, and when did it happen?" from the pace history (docs/features/insights/computation.md §4c.5,
 * prediction-research.md §4): the pace curve per piece count, the biggest jumps (a solve that moved the pace more
 * than 3 % faster at once, with that solve and its puzzle), a plateau (the pace within ±2 % of today's for 20+ first
 * tries over 60+ days) and, at 500 pieces, the typical newcomer's curve from the same first pace. One statement - two
 * with the "on an average puzzle" line (members): the pace is the weighted median of raw first-try times, so a run of
 * easy or hard puzzles moves it; that line is the same baseline rule (PlayerBaselineCalculator::weightedBaselineSeconds())
 * over each first try's time ÷ its puzzle's difficulty score, i.e. the pace on a puzzle of average difficulty.
 */
readonly final class ImprovementCurve
{
    /** ln(0.97): a step at least this negative is a jump */
    public const float JUMP_STEP = -0.030459207484708574;
    public const int JUMPS_SHOWN = 5;
    public const float PLATEAU_BAND = 0.02;
    public const int PLATEAU_MINIMUM_FIRST_TRIES = 20;
    public const int PLATEAU_MINIMUM_DAYS = 60;

    /**
     * The typical change of the 500-piece pace against the first one after N qualifying first attempts (production
     * copy 2026-10, measured from the 6th solve - prediction-research.md §4). Log-linear between the points, not beyond
     * the last one.
     */
    public const array TYPICAL_500 = [5 => 0.0, 25 => -0.045, 50 => -0.076, 100 => -0.122, 150 => -0.150, 300 => -0.210];

    /** The "on an average puzzle" line: at most this many points (evenly spread first tries + the last), each a weighted median over the first tries so far */
    public const int AVERAGE_PUZZLE_MAX_POINTS = 60;

    public function __construct(
        private GetInsightsPaceHistory $getInsightsPaceHistory,
        private PlayerBaselineCalculator $baselineCalculator,
    ) {
    }

    /**
     * @param bool $withAveragePuzzle the "on an average puzzle" line too (one more statement - only members see the curve)
     */
    public function build(string $playerId, bool $withAveragePuzzle = false): ImprovementCurveResult
    {
        $rows = $this->getInsightsPaceHistory->forPlayer($playerId);

        if ($withAveragePuzzle === false || $rows === []) {
            return self::fromRows($rows);
        }

        return self::fromRows(
            $rows,
            $this->getInsightsPaceHistory->qualifyingFirstTries($playerId),
            $this->baselineCalculator->weightedBaselineSeconds(...),
        );
    }

    /**
     * @param list<PaceHistoryRow> $rows by piece count, in time order
     * @param list<QualifyingFirstTry> $firstTries by piece count, in solve order (GetInsightsPaceHistory::qualifyingFirstTries())
     * @param null|callable(non-empty-list<array{seconds: int, solved_at: \DateTimeImmutable}>, \DateTimeImmutable): int $weightedBaseline
     *        the one baseline rule (PlayerBaselineCalculator::weightedBaselineSeconds()); null = no "on an average puzzle" line
     */
    public static function fromRows(array $rows, array $firstTries = [], null|callable $weightedBaseline = null): ImprovementCurveResult
    {
        /** @var array<int, non-empty-list<PaceHistoryRow>> $bySize */
        $bySize = [];

        foreach ($rows as $row) {
            $bySize[$row->piecesCount][] = $row;
        }

        /** @var array<int, list<QualifyingFirstTry>> $firstTriesBySize */
        $firstTriesBySize = [];

        foreach ($firstTries as $firstTry) {
            $firstTriesBySize[$firstTry->piecesCount][] = $firstTry;
        }

        $sizes = [];

        foreach ($bySize as $piecesCount => $sizeRows) {
            $averagePuzzle = $weightedBaseline !== null ? self::averagePuzzlePoints($firstTriesBySize[$piecesCount] ?? [], $weightedBaseline) : [];
            $sizes[] = self::size($piecesCount, $sizeRows, $averagePuzzle);
        }

        usort($sizes, static fn (ImprovementCurveSize $a, ImprovementCurveSize $b): int => $b->firstTries <=> $a->firstTries ?: $a->piecesCount <=> $b->piecesCount);

        return new ImprovementCurveResult($sizes);
    }

    /**
     * The typical change after $firstTries first attempts at 500 pieces; null beyond the measured range.
     */
    public static function typicalChange(int $firstTries): null|float
    {
        $previousCount = null;
        $previousChange = null;

        foreach (self::TYPICAL_500 as $count => $change) {
            if ($firstTries === $count) {
                return $change;
            }

            if ($firstTries < $count) {
                if ($previousCount === null || $previousChange === null) {
                    return null;
                }

                $share = (log($firstTries) - log($previousCount)) / (log($count) - log($previousCount));

                return $previousChange + $share * ($change - $previousChange);
            }

            $previousCount = $count;
            $previousChange = $change;
        }

        return null;
    }

    /**
     * The pace on a puzzle of average difficulty after the k-th qualifying first try: the weighted median (ages to the
     * k-th solve, like the pace history) of time ÷ difficulty score over the rated first tries 1..k - from
     * PlayerBaselineCalculator::MINIMUM_SOLVE_COUNT rated ones on; a puzzle not rated yet has no difficulty to take
     * out, so it is left out of this line only. At most AVERAGE_PUZZLE_MAX_POINTS points (each one a median over all
     * first tries so far).
     *
     * @param list<QualifyingFirstTry> $firstTries one piece count, in solve order
     * @param callable(non-empty-list<array{seconds: int, solved_at: \DateTimeImmutable}>, \DateTimeImmutable): int $weightedBaseline
     * @return list<PacePoint> x = first tries so far (the pace history's qualifying count)
     */
    public static function averagePuzzlePoints(array $firstTries, callable $weightedBaseline): array
    {
        $count = count($firstTries);
        $from = PlayerBaselineCalculator::MINIMUM_SOLVE_COUNT;

        if ($count < $from) {
            return [];
        }

        // Evenly spread first-try counts from the 5th to the last
        $counts = [];
        $span = $count - $from;
        $points = min(self::AVERAGE_PUZZLE_MAX_POINTS, $span + 1);

        for ($i = 0; $i < $points; $i++) {
            $counts[$points === 1 ? $count : $from + (int) round($i * $span / ($points - 1))] = true;
        }

        $result = [];
        $rated = [];
        $index = 0;

        foreach (array_keys($counts) as $k) {
            for (; $index < $k; $index++) {
                $firstTry = $firstTries[$index];

                if ($firstTry->difficultyScore !== null && $firstTry->difficultyScore > 0 && $firstTry->seconds > 0) {
                    $rated[] = ['seconds' => (int) round($firstTry->seconds / $firstTry->difficultyScore), 'solved_at' => $firstTry->solvedAt];
                }
            }

            if ($rated === [] || count($rated) < $from) {
                continue;
            }

            $at = $firstTries[$k - 1]->solvedAt;
            $result[] = new PacePoint($at, $k, $weightedBaseline($rated, $at));
        }

        return $result;
    }

    /**
     * @param non-empty-list<PaceHistoryRow> $rows
     * @param list<PacePoint> $averagePuzzle the "on an average puzzle" line (averagePuzzlePoints())
     */
    private static function size(int $piecesCount, array $rows, array $averagePuzzle = []): ImprovementCurveSize
    {
        $first = $rows[0];
        $last = $rows[count($rows) - 1];

        /** @var array<string, PacePoint> $daily */
        $daily = [];
        $jumps = [];
        $steps = 0;

        foreach ($rows as $row) {
            $daily[$row->validFrom->format('Y-m-d')] = new PacePoint($row->validFrom, $row->qualifyingCount, $row->baselineSeconds);

            if ($row->step === null) {
                continue;
            }

            $steps++;

            if ($row->step <= self::JUMP_STEP) {
                $jumps[] = new PaceJump(
                    date: $row->validFrom,
                    timeId: $row->timeId,
                    puzzle: $row->puzzle,
                    solveSeconds: $row->solveSeconds,
                    paceBeforeSeconds: (int) round($row->baselineSeconds / exp($row->step)),
                    paceAfterSeconds: $row->baselineSeconds,
                    change: exp($row->step) - 1.0,
                );
            }
        }

        $jumpsCount = count($jumps);
        usort($jumps, static fn (PaceJump $a, PaceJump $b): int => $a->change <=> $b->change ?: $a->date <=> $b->date);

        $typicalCurve = [];
        $typicalChange = null;

        $averagePuzzle = count($averagePuzzle) >= 2 ? $averagePuzzle : [];
        $averageFirst = $averagePuzzle[0] ?? null;
        $averageLast = $averagePuzzle !== [] ? $averagePuzzle[count($averagePuzzle) - 1] : null;
        // The typical newcomer starts where you started on a puzzle of average difficulty when that line starts with
        // the pace history (the first first tries' own difficulty no longer sets the start - an easy first few made
        // every later pace look like falling behind); else from the first pace as it was
        $typicalFromAveragePuzzle = $averageFirst !== null && $averageFirst->firstTries === $first->qualifyingCount && $averageFirst->paceSeconds > 0;
        $typicalStart = $typicalFromAveragePuzzle ? $averageFirst->paceSeconds : $first->baselineSeconds;

        if ($piecesCount === 500 && $typicalStart > 0) {
            foreach (self::TYPICAL_500 as $count => $change) {
                if ($count >= $first->qualifyingCount && $count <= $last->qualifyingCount) {
                    $typicalCurve[] = new TypicalPacePoint($count, (int) round($typicalStart * (1.0 + $change)));
                }
            }

            $typicalChange = self::typicalChange($last->qualifyingCount);
        }

        return new ImprovementCurveSize(
            piecesCount: $piecesCount,
            points: array_values($daily),
            firstPaceSeconds: $first->baselineSeconds,
            paceSeconds: $last->baselineSeconds,
            firstTries: $last->qualifyingCount,
            changeSinceFirst: $first->baselineSeconds > 0 ? $last->baselineSeconds / $first->baselineSeconds - 1.0 : 0.0,
            typicalChange: $typicalChange,
            typicalCurve: $typicalCurve,
            biggestJumps: array_slice($jumps, 0, self::JUMPS_SHOWN),
            jumpsCount: $jumpsCount,
            stepsCount: $steps,
            plateau: self::plateau($rows),
            averagePuzzlePoints: $averagePuzzle,
            averagePuzzleChange: $averageFirst !== null && $averageLast !== null && $averageFirst->paceSeconds > 0
                ? $averageLast->paceSeconds / $averageFirst->paceSeconds - 1.0
                : null,
            typicalFromAveragePuzzle: $typicalFromAveragePuzzle && $typicalCurve !== [],
        );
    }

    /**
     * @param non-empty-list<PaceHistoryRow> $rows
     */
    private static function plateau(array $rows): null|PacePlateau
    {
        $last = $rows[count($rows) - 1];

        if ($last->baselineSeconds <= 0) {
            return null;
        }

        $since = $last;
        $count = 0;

        for ($i = count($rows) - 1; $i >= 0; $i--) {
            $row = $rows[$i];

            if ($row->baselineSeconds <= 0 || abs(log($row->baselineSeconds / $last->baselineSeconds)) > self::PLATEAU_BAND) {
                break;
            }

            $since = $row;
            $count++;
        }

        if ($count < self::PLATEAU_MINIMUM_FIRST_TRIES || $since->validFrom->diff($last->validFrom)->days < self::PLATEAU_MINIMUM_DAYS) {
            return null;
        }

        return new PacePlateau($since->validFrom, $count, $last->baselineSeconds);
    }
}
