<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\FirstAttemptSet;
use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Value\MetricConfidence;
use Symfony\Contracts\Service\ResetInterface;

final class PuzzleDifficultyCalculator implements ResetInterface
{
    private const int MINIMUM_INDICES = 5;
    private const float OUTLIER_CEILING = 5.0;

    private null|FirstAttemptSet $preloaded = null;

    /** @var array<string, list<float>> puzzle => its censored bounds, loaded with $preloaded */
    private array $preloadedCensored = [];

    public function __construct(
        private readonly PlayerBaselineCalculator $baselineCalculator,
        private readonly PaceTimelineLoader $paceTimelineLoader,
    ) {
    }

    /**
     * Bulk-load every qualifying first attempt with its solver's pace as of the solve: one query for
     * the solves (through a cursor), one for the whole pace history, the lookups in PHP. Returns the set, which the
     * batch's prediction model step works on too.
     */
    public function preloadAllData(null|PaceTimeline $timeline = null): FirstAttemptSet
    {
        $timeline ??= $this->paceTimelineLoader->all();

        $this->preloaded = FirstAttemptSet::build(
            $this->baselineCalculator->streamQualifyingFirstAttemptsInPaceOrder(),
            $timeline,
        );

        // The censored first tries (unfinished results) - a handful, kept apart from the set: the prediction model's fit
        // works on the set and on timed attempts only
        $this->preloadedCensored = [];

        foreach ($this->baselineCalculator->iterateCensoredFirstAttempts() as $row) {
            $pace = $timeline->paceAt($row['player_id'], (int) $row['pieces_count'], (float) $row['solved_ts'], (float) $row['tracked_ts']);
            $bound = $pace !== null ? self::censoredBound((int) $row['time_limit_seconds'], $pace) : null;

            if ($bound !== null) {
                $this->preloadedCensored[$row['puzzle_id']][] = $bound;
            }
        }

        return $this->preloaded;
    }

    public function clearPreloadedData(): void
    {
        $this->preloaded = null;
        $this->preloadedCensored = [];
    }

    public function reset(): void
    {
        $this->preloaded = null;
        $this->preloadedCensored = [];
    }

    /**
     * @return array{
     *     difficulty_score: float|null,
     *     difficulty_tier: DifficultyTier|null,
     *     confidence: MetricConfidence,
     *     sample_size: int,
     *     indices_p25: float|null,
     *     indices_p75: float|null,
     *     sum_log_indices: float,
     *     censored_count: int,
     *     is_lower_bound: bool,
     * }
     */
    public function calculateForPuzzle(string $puzzleId): array
    {
        if ($this->preloaded !== null) {
            return $this->calculateFromIndices($this->preloaded->indicesOfPuzzle($puzzleId), $this->preloadedCensored[$puzzleId] ?? []);
        }

        [$solves, $censored] = $this->fetchFirstAttemptsWithBaselines($puzzleId) ?? [[], []];

        return $this->calculateFromSolves($solves, $censored);
    }

    /**
     * calculateForPuzzle(), or null while the pace history is not built (PaceHistoryReadiness) - the
     * incremental handler's way: the readiness comes with the solves, in the same statement.
     *
     * @return null|array{
     *     difficulty_score: float|null,
     *     difficulty_tier: DifficultyTier|null,
     *     confidence: MetricConfidence,
     *     sample_size: int,
     *     indices_p25: float|null,
     *     indices_p75: float|null,
     *     sum_log_indices: float,
     *     censored_count: int,
     *     is_lower_bound: bool,
     * }
     */
    public function calculateForPuzzleOnBuiltPaceHistory(string $puzzleId): null|array
    {
        $loaded = $this->fetchFirstAttemptsWithBaselines($puzzleId);

        return $loaded !== null ? $this->calculateFromSolves($loaded[0], $loaded[1]) : null;
    }

    /**
     * Difficulty from the first attempts of a puzzle (one per player), each with its solver's pace as
     * of that solve (PaceTimeline::paceAt()). Shared with PredictionReconstructor, which passes only
     * the first attempts before a past solve.
     *
     * sample_size is k, the number of indices; sum_log_indices is the sum of their natural logs - with
     * k the input of a shrunk difficulty on read, also for k < 5 (0.0 for k = 0).
     *
     * Censored first tries (unfinished results of players without a timed first attempt on the puzzle) come as
     * $censored: the round's time limit and the solver's pace at the try - "at least limit ÷ pace" (censoredBound()).
     *
     * @param list<array{seconds_to_solve: int|string, baseline_seconds: int|string}> $solves
     * @param list<array{limit_seconds: int|string, baseline_seconds: int|string}> $censored
     * @return array{
     *     difficulty_score: float|null,
     *     difficulty_tier: DifficultyTier|null,
     *     confidence: MetricConfidence,
     *     sample_size: int,
     *     indices_p25: float|null,
     *     indices_p75: float|null,
     *     sum_log_indices: float,
     *     censored_count: int,
     *     is_lower_bound: bool,
     * }
     */
    public function calculateFromSolves(array $solves, array $censored = []): array
    {
        $bounds = [];

        foreach ($censored as $row) {
            $bound = self::censoredBound((int) $row['limit_seconds'], (int) $row['baseline_seconds']);

            if ($bound !== null) {
                $bounds[] = $bound;
            }
        }

        return $this->calculateFromIndices($this->computeDifficultyIndices($solves), $bounds);
    }

    /**
     * calculateFromSolves() from the indices themselves (FirstAttemptSet holds them).
     *
     * Without censored bounds this is the plain median and the interpolated quartiles of the indices, exactly as it
     * always was. With them (docs/features/puzzle-intelligence/README.md "Unfinished results"): the Kaplan–Meier
     * median and quartiles over the indices and the bounds ("at least …"); a quantile the curve never reaches (more
     * than half of the solvers stopped above every finished index) is the quantile of the indices and bounds taken
     * as values - a lower bound of the real one (is_lower_bound for the median). The bounds only refine a score
     * that 5 timed indices earn: the minimum, the confidence, sample_size and sum_log_indices are the timed indices'
     * (the inputs of the shrunk difficulty and of the prediction model's priors); censored_count counts every bound
     * given. A bound below the smallest index cannot move the curve and changes nothing.
     *
     * @param list<float> $indices
     * @param list<float> $censoredBounds each 0 < bound <= 5 (censoredBound())
     * @return array{
     *     difficulty_score: float|null,
     *     difficulty_tier: DifficultyTier|null,
     *     confidence: MetricConfidence,
     *     sample_size: int,
     *     indices_p25: float|null,
     *     indices_p75: float|null,
     *     sum_log_indices: float,
     *     censored_count: int,
     *     is_lower_bound: bool,
     * }
     */
    public function calculateFromIndices(array $indices, array $censoredBounds = []): array
    {
        // Sorted before summing: the same indices always give the same sum, whatever order they came in
        sort($indices);
        sort($censoredBounds);

        $sumLogIndices = round(array_sum(array_map(log(...), $indices)), 9);
        $censoredCount = count($censoredBounds);
        // The score, its tier and its confidence are earned by timed indices alone - the bounds only refine a score
        // that 5 timed indices already earn (never a score from "at least …" values alone)
        $confidence = MetricConfidence::fromSampleSize(count($indices), self::MINIMUM_INDICES);

        if (count($indices) < self::MINIMUM_INDICES) {
            return [
                'difficulty_score' => null,
                'difficulty_tier' => null,
                'confidence' => $confidence,
                'sample_size' => count($indices),
                'indices_p25' => null,
                'indices_p75' => null,
                'sum_log_indices' => $sumLogIndices,
                'censored_count' => $censoredCount,
                'is_lower_bound' => false,
            ];
        }

        // A bound below the smallest index leaves the risk set before the first event - it cannot move the curve, so
        // it changes nothing at all (also not the way the quartiles are computed)
        $smallestIndex = $indices[0];
        $censoredBounds = array_values(array_filter($censoredBounds, static fn (float $bound): bool => $bound >= $smallestIndex));

        if ($censoredBounds === []) {
            $score = $this->computeMedianFromSorted($indices);

            return [
                'difficulty_score' => round($score, 4),
                'difficulty_tier' => DifficultyTier::fromScore($score),
                'confidence' => $confidence,
                'sample_size' => count($indices),
                'indices_p25' => round($this->computePercentile($indices, 25), 4),
                'indices_p75' => round($this->computePercentile($indices, 75), 4),
                'sum_log_indices' => $sumLogIndices,
                'censored_count' => $censoredCount,
                'is_lower_bound' => false,
            ];
        }

        $curve = self::kaplanMeierSteps($indices, $censoredBounds);
        $asValues = array_merge($indices, $censoredBounds);
        sort($asValues);

        $median = self::kaplanMeierQuantile($curve, 0.5);
        $p25 = self::kaplanMeierQuantile($curve, 0.25) ?? $this->computePercentile($asValues, 25);
        $p75 = self::kaplanMeierQuantile($curve, 0.75) ?? $this->computePercentile($asValues, 75);
        $score = $median ?? $this->computeMedianFromSorted($asValues);

        return [
            'difficulty_score' => round($score, 4),
            'difficulty_tier' => DifficultyTier::fromScore($score),
            'confidence' => $confidence,
            'sample_size' => count($indices),
            'indices_p25' => round($p25, 4),
            'indices_p75' => round(max($p75, $p25), 4),
            'sum_log_indices' => $sumLogIndices,
            'censored_count' => $censoredCount,
            'is_lower_bound' => $median === null,
        ];
    }

    /**
     * The censored index of an unfinished first try: the round's time limit ÷ the solver's pace at the try - the real
     * index is at least this. Capped at the outlier ceiling (5.0): a bound above it still says "above the ceiling",
     * never dropped like a timed index there, and a heavy-censoring puzzle can never reach a difficulty no finished
     * solve could. Null without a limit or a pace.
     */
    public static function censoredBound(int $limitSeconds, int $paceSeconds): null|float
    {
        if ($limitSeconds <= 0 || $paceSeconds <= 0) {
            return null;
        }

        return min($limitSeconds / $paceSeconds, self::OUTLIER_CEILING);
    }

    /**
     * The Kaplan–Meier curve of the indices (events) with the bounds (right-censored): each distinct index with the
     * share of solvers still above it after it. A bound equal to an index is still at risk at that index (the usual
     * convention: censored after the events of the same value).
     *
     * @param list<float> $sortedIndices
     * @param list<float> $sortedBounds
     * @return list<array{0: float, 1: float}> index, survival after it - ascending
     */
    private static function kaplanMeierSteps(array $sortedIndices, array $sortedBounds): array
    {
        $atRisk = count($sortedIndices) + count($sortedBounds);
        $survival = 1.0;
        $steps = [];
        $i = 0;
        $b = 0;
        $indexCount = count($sortedIndices);
        $boundCount = count($sortedBounds);

        while ($i < $indexCount) {
            $value = $sortedIndices[$i];

            // Bounds below this index left the risk set before it
            while ($b < $boundCount && $sortedBounds[$b] < $value) {
                $atRisk--;
                $b++;
            }

            $events = 0;

            while ($i < $indexCount && $sortedIndices[$i] === $value) {
                $events++;
                $i++;
            }

            $survival *= 1.0 - $events / $atRisk;
            $steps[] = [$value, $survival];
            $atRisk -= $events;
        }

        return $steps;
    }

    /**
     * The q-quantile of a Kaplan–Meier curve: the first index after which at most 1 - q of the solvers are left; when
     * exactly 1 - q are left after an index, the middle of it and the next one (the even-count median's convention).
     * Null when the curve never gets there (too many solvers stopped above every index).
     *
     * @param list<array{0: float, 1: float}> $steps
     */
    private static function kaplanMeierQuantile(array $steps, float $q): null|float
    {
        $target = 1.0 - $q;

        foreach ($steps as $position => [$value, $survival]) {
            if (abs($survival - $target) < 1e-12) {
                return isset($steps[$position + 1]) ? ($value + $steps[$position + 1][0]) / 2.0 : $value;
            }

            if ($survival < $target) {
                return $value;
            }
        }

        return null;
    }

    /**
     * First attempt of every qualifying player of a puzzle, with the player's pace as of that solve, and the censored
     * first tries (unfinished, PlayerBaselineCalculator::censoredFirstAttemptsQuery()) with theirs; null while the pace
     * history is not built.
     *
     * @return null|array{0: list<array{seconds_to_solve: int|string, baseline_seconds: int|string}>, 1: list<array{limit_seconds: int|string, baseline_seconds: int|string}>}
     */
    private function fetchFirstAttemptsWithBaselines(string $puzzleId): null|array
    {
        $loaded = $this->paceTimelineLoader->forPuzzleFirstAttempts($puzzleId);

        if ($loaded === null) {
            return null;
        }

        [$firstAttempts, $timeline, $censoredAttempts] = $loaded;

        $solves = [];

        foreach ($firstAttempts as $row) {
            $pace = $timeline->paceAt($row['player_id'], (int) $row['pieces_count'], (float) $row['solved_ts'], (float) $row['tracked_ts']);

            if ($pace !== null) {
                $solves[] = ['seconds_to_solve' => $row['seconds_to_solve'], 'baseline_seconds' => $pace];
            }
        }

        $censored = [];

        foreach ($censoredAttempts as $row) {
            $pace = $timeline->paceAt($row['player_id'], (int) $row['pieces_count'], (float) $row['solved_ts'], (float) $row['tracked_ts']);

            if ($pace !== null) {
                $censored[] = ['limit_seconds' => $row['time_limit_seconds'], 'baseline_seconds' => $pace];
            }
        }

        return [$solves, $censored];
    }

    /**
     * Each qualifying player contributes exactly one index (their first attempt).
     *
     * @param list<array{seconds_to_solve: int|string, baseline_seconds: int|string}> $rows
     * @return list<float>
     */
    private function computeDifficultyIndices(array $rows): array
    {
        $indices = [];

        foreach ($rows as $row) {
            $baselineSeconds = (int) $row['baseline_seconds'];

            if ($baselineSeconds <= 0) {
                continue;
            }

            $index = (int) $row['seconds_to_solve'] / $baselineSeconds;

            // Apply outlier ceiling; a 0-second time is no measurement (and has no log for sum_log_indices)
            if ($index <= 0.0 || $index > self::OUTLIER_CEILING) {
                continue;
            }

            $indices[] = $index;
        }

        return $indices;
    }

    /**
     * @param list<float> $sortedValues Already sorted ascending
     */
    private function computeMedianFromSorted(array $sortedValues): float
    {
        $count = count($sortedValues);
        $mid = intdiv($count, 2);

        if ($count % 2 === 0) {
            return ($sortedValues[$mid - 1] + $sortedValues[$mid]) / 2.0;
        }

        return $sortedValues[$mid];
    }

    /**
     * Linear interpolation percentile on already-sorted values.
     *
     * @param list<float> $sortedValues Already sorted ascending
     * @param int $percentile 0-100
     */
    private function computePercentile(array $sortedValues, int $percentile): float
    {
        $count = count($sortedValues);

        if ($count === 1) {
            return $sortedValues[0];
        }

        $rank = ($percentile / 100.0) * ($count - 1);
        $lower = (int) floor($rank);
        $upper = (int) ceil($rank);
        $fraction = $rank - $lower;

        if ($lower === $upper) {
            return $sortedValues[$lower];
        }

        return $sortedValues[$lower] + $fraction * ($sortedValues[$upper] - $sortedValues[$lower]);
    }
}
