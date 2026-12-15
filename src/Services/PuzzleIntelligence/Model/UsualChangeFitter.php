<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Model;

use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChange;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChangeHistory;
use SpeedPuzzling\Web\Value\LastSolve;
use SpeedPuzzling\Web\Value\PastRepeat;
use SpeedPuzzling\Web\Value\PredictedSolve;
use SpeedPuzzling\Web\Value\UsualChangeModel;

/**
 * Fits v13 (UsualChangeModel, README "Candidate v13") in two passes over the same solves: the usual change per kind of
 * repeat (a weighted mean), then per gap group a Huber fit of v12's miss on the terms. Recent solves weigh more (half-life
 * HALF_LIFE_DAYS). The solves come as a stream ordered by player, then (solved, tracked); only the window's few numbers of
 * each are kept.
 */
readonly final class UsualChangeFitter
{
    public const int WINDOW_DAYS = 540;
    private const float HALF_LIFE_DAYS = 180.0;
    private const float DELTA = 0.08;
    private const float RIDGE = 0.000001;
    /** Fewer repeats after many solves than this have no mean of their own: the later tries' (95 were the fewest measured) */
    private const int MINIMUM_OF_MANY = 50;

    public function __construct(
        // In every gap group
        private int $minimumRows = 500,
    ) {
    }

    /**
     * @param callable(): iterable<PredictedSolve> $solves every solve there is, asked for twice
     * @return null|UsualChangeModel null = too few rows in one of the groups
     */
    public function fit(callable $solves, float $until): null|UsualChangeModel
    {
        $from = $until - self::WINDOW_DAYS * 86400;
        $weight = static fn (PredictedSolve $solve): float => 0.5 ** (($until - $solve->solved) / 86400 / self::HALF_LIFE_DAYS);
        $changes = $totals = array_fill(0, UsualChange::KINDS, 0.0);
        $counts = array_fill(0, UsualChange::KINDS, 0);

        foreach (self::repeats($solves()) as [$solve, $last]) {
            if (self::isFitted($solve, $from, $until)) {
                $kind = UsualChange::kind($last->gapDays, $last->solves);
                $changes[$kind] += $weight($solve) * UsualChange::change($solve->seconds, $last->seconds);
                $totals[$kind] += $weight($solve);
                $counts[$kind]++;
            }
        }

        $usual = array_map(static fn (float $change, float $total): float => $total > 0.0 ? round($change / $total, 6) : 0.0, $changes, $totals);

        for ($later = 0; $later < UsualChange::KINDS; $later += 3) {
            $usual[$later + 2] = $counts[$later + 2] >= self::MINIMUM_OF_MANY ? $usual[$later + 2] : $usual[$later];
        }

        $usual = array_values($usual);

        $design = $targets = $weights = array_fill_keys(UsualChange::GROUPS, []);

        foreach (self::repeats($solves()) as [$solve, $last, $known]) {
            if (self::isFitted($solve, $from, $until) === false || $solve->v12 === null || $solve->v7 === null) {
                continue;
            }

            $kind = UsualChange::kind($last->gapDays, $last->solves);
            $group = UsualChange::group($kind);
            $design[$group][] = UsualChange::terms($known, $kind, log($solve->v12 / $last->seconds), log($solve->v12 / $solve->v7), $usual);
            $targets[$group][] = log($solve->seconds / $solve->v12);
            $weights[$group][] = $weight($solve);
        }

        $coefficients = [];

        foreach (UsualChange::GROUPS as $group) {
            if (count($targets[$group]) < $this->minimumRows) {
                return null;
            }

            $beta = CandidateModelFitter::huber($design[$group], $targets[$group], self::DELTA, ridge: self::RIDGE, sampleWeights: $weights[$group]);
            $coefficients[$group] = array_combine(UsualChangeModel::TERMS, array_map(static fn (float $value): float => round($value, 6), $beta));
        }

        return new UsualChangeModel($usual, $coefficients);
    }

    /**
     * Every repeat with both predictions, what was known of the puzzle and the player's repeats known then.
     *
     * @param iterable<PredictedSolve> $solves ordered by player, then (solved, tracked)
     * @return iterable<array{0: PredictedSolve, 1: LastSolve, 2: list<PastRepeat>}>
     */
    public static function repeats(iterable $solves): iterable
    {
        $player = null;
        $history = new UsualChangeHistory();

        foreach ($solves as $solve) {
            if ($solve->player !== $player) {
                $player = $solve->player;
                $history = new UsualChangeHistory();
            }

            if ($solve->v12 !== null && $solve->v7 !== null) {
                $last = $history->last($solve->puzzle, $solve->solved, $solve->tracked);

                if ($last !== null) {
                    yield [$solve, $last, $history->known($last, $solve->solved, $solve->tracked)];
                }
            }

            $history->add($solve->puzzle, $solve->seconds, $solve->solved, $solve->tracked, $solve->v12, $solve->v7);
        }
    }

    /**
     * Recorded after the end = not known at it, however early it was solved
     */
    private static function isFitted(PredictedSolve $solve, float $from, float $until): bool
    {
        return $solve->solved >= $from && $solve->solved < $until && $solve->tracked < $until;
    }
}
