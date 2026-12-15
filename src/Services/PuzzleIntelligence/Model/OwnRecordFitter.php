<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Model;

use SpeedPuzzling\Web\Services\PuzzleIntelligence\OwnRecord;
use SpeedPuzzling\Web\Value\CandidateFeatures;
use SpeedPuzzling\Web\Value\OwnRecordInputs;
use SpeedPuzzling\Web\Value\OwnRecordPart;
use SpeedPuzzling\Web\Value\OwnRecordRow;
use SpeedPuzzling\Web\Value\PiecesGroup;

/**
 * Fits one kind of v12 (OwnRecordPart, README "Candidate v12") on solves with their base predictions: the repeats' centre by
 * a Huber fit (δ CENTRE_DELTA), then the width's factor by the Laplace likelihood of |what is left| ÷ the base's width (a
 * convex problem: Newton steps), then one constant per range end so that 10 / 25 / 75 / 90 % of the window's solves lie
 * below it. Recent solves weigh more (half-life HALF_LIFE_DAYS) in the first two.
 *
 * The rows come as a stream ordered by player, then (solved, tracked); only the window's few numbers per row are kept.
 */
readonly final class OwnRecordFitter
{
    public const float HALF_LIFE_DAYS = 180.0;
    public const int MINIMUM_ROWS = 500;
    private const float CENTRE_DELTA = 0.08;
    private const float RIDGE = 0.000001;
    private const int NEWTON_STEPS = 25;
    private const array ENDS = [0.10, 0.25, 0.75, 0.90];

    /**
     * Every row with what v12 reads about its player before it.
     *
     * @param iterable<OwnRecordRow> $rows one kind, ordered by player, then (solved, tracked)
     * @param array<string, list<float>> $activity every player's results of any kind as a flat list solved, tracked,
     *                                             solved, tracked … in that order
     * @return iterable<array{0: OwnRecordRow, 1: OwnRecordInputs}>
     */
    public static function withInputs(iterable $rows, array $activity): iterable
    {
        $player = null;
        /** @var list<array{0: float, 1: float, 2: PiecesGroup}> $results */
        $results = [];
        /** @var list<array{0: float, 1: float}> $moments when the results were solved and recorded */
        $moments = [];
        $all = [];

        foreach ($rows as $row) {
            if ($row->player !== $player) {
                $player = $row->player;
                [$results, $moments] = [[], []];
                $all = $activity[$player] ?? [];
            }

            $day = OwnRecord::dayOf($row->solved);

            yield [$row, OwnRecord::inputs(self::known($results, $moments, $row->solved, $row->tracked), $row->group, self::knownDays($all, $row->solved, $row->tracked), $day)];

            $miss = OwnRecord::miss($row->seconds, $row->predicted);
            $size = OwnRecord::size($miss, $row->low80, $row->high80);

            if ($size !== null) {
                $results[] = [$miss, $size, $row->group];
                $moments[] = [$row->solved, $row->tracked];
            }
        }
    }

    /**
     * @param iterable<array{0: OwnRecordRow, 1: OwnRecordInputs}> $samples withInputs()' rows
     * @return null|OwnRecordPart null = too few rows
     */
    public function fit(iterable $samples, float $from, float $to, CandidateFeatures $features, bool $repeat): null|OwnRecordPart
    {
        $centreTerms = $repeat ? array_keys(array_filter(OwnRecordPart::CENTRE_TERMS, $features->on(...))) : [];
        $widthTerms = array_keys(array_filter(OwnRecordPart::WIDTH_TERMS, $features->on(...)));
        [$centreDesign, $widthDesign, $errors, $weights, $sizes] = [[], [], [], [], []];
        $ends = [[], [], [], []];
        $newest = 0.0;

        foreach ($samples as [$row, $inputs]) {
            if ($row->solved < $from || $row->solved >= $to || $row->high80 <= $row->low80 || ($repeat && $row->gapDays === null)) {
                continue;
            }

            if ($repeat) {
                $values = OwnRecordPart::centreTerms($inputs, $row->gapDays ?? 0);
                $centreDesign[] = [1.0, ...array_map(static fn (string $term): float => $values[$term], $centreTerms)];
            }

            $values = OwnRecordPart::widthTerms($inputs);
            $widthDesign[] = [1.0, ...array_map(static fn (string $term): float => $values[$term], $widthTerms)];
            $errors[] = OwnRecord::miss($row->seconds, $row->predicted);
            $sizes[] = log($row->high80 / $row->low80) / OwnRecord::RANGE_SIGMAS;
            $weights[] = $row->solved;
            $newest = max($newest, $row->solved);

            foreach ([$row->low80, $row->low50, $row->high50, $row->high80] as $index => $end) {
                $ends[$index][] = log($end / $row->predicted);
            }
        }

        $count = count($errors);

        if ($count < self::MINIMUM_ROWS) {
            return null;
        }

        foreach ($weights as $n => $solved) {
            $weights[$n] = 0.5 ** (($newest - $solved) / 86400 / self::HALF_LIFE_DAYS);
        }

        $centre = [];

        if ($repeat) {
            $beta = CandidateModelFitter::huber($centreDesign, $errors, self::CENTRE_DELTA, ridge: self::RIDGE, sampleWeights: $weights);

            foreach ($centreDesign as $n => $row) {
                foreach ($row as $i => $value) {
                    $errors[$n] -= $beta[$i] * $value;
                }
            }

            $centre = self::named($beta, $centreTerms);
        }

        unset($centreDesign);

        foreach ($sizes as $n => $width) {
            $sizes[$n] = min(abs($errors[$n]) / $width, OwnRecord::SIZE_CLIP) / OwnRecord::ORDINARY_SIZE;
        }

        $width = self::named(self::scale($widthDesign, $sizes, $weights), $widthTerms);
        $calibration = [];

        foreach (self::ENDS as $index => $level) {
            $ratios = [];

            foreach ($ends[$index] as $n => $end) {
                $logFactor = $width['intercept'];

                foreach ($widthTerms as $i => $term) {
                    $logFactor += $width[$term] * $widthDesign[$n][$i + 1];
                }

                $factor = max(OwnRecordPart::WIDTH_MIN, min(OwnRecordPart::WIDTH_MAX, exp($logFactor)));

                if ($end * $factor !== 0.0) {
                    $ratios[] = $errors[$n] / ($end * $factor);
                }
            }

            sort($ratios);
            // A lower end is negative: dividing turns the order round
            $calibration[$index] = $ratios !== [] ? round(PredictionModelFitter::quantile($ratios, $level < 0.5 ? 1.0 - $level : $level), 5) : 1.0;
        }

        return new OwnRecordPart($centre, $width, [$calibration[0], $calibration[1], $calibration[2], $calibration[3]]);
    }

    /**
     * The θ that minimises Σ w (θ·x + y e^(-θ·x)): y's scale as a function of x (a Laplace miss). Convex; Newton.
     *
     * @param list<list<float>> $design
     * @param list<float> $sizes
     * @param list<float> $weights
     * @return list<float>
     */
    private static function scale(array $design, array $sizes, array $weights): array
    {
        $size = count($design[0] ?? []);
        $theta = array_fill(0, $size, 0.0);

        for ($step = 0; $step < self::NEWTON_STEPS; $step++) {
            $gradient = array_fill(0, $size, 0.0);
            $hessian = array_fill(0, $size, array_fill(0, $size, 0.0));

            foreach ($design as $n => $row) {
                $log = 0.0;

                foreach ($row as $i => $x) {
                    $log += $theta[$i] * $x;
                }

                $scaled = $weights[$n] * $sizes[$n] * exp(-$log);
                $slope = $scaled - $weights[$n];

                for ($i = 0; $i < $size; $i++) {
                    $gradient[$i] += $slope * $row[$i];

                    for ($j = $i; $j < $size; $j++) {
                        $hessian[$i][$j] += $scaled * $row[$i] * $row[$j];
                    }
                }
            }

            for ($i = 0; $i < $size; $i++) {
                for ($j = 0; $j < $i; $j++) {
                    $hessian[$i][$j] = $hessian[$j][$i];
                }

                $hessian[$i][$i] += self::RIDGE;
            }

            $change = TasteFitter::solve($hessian, $gradient);
            $largest = 0.0;

            foreach ($change as $i => $delta) {
                // A step of the exponent: bounded, so that a far start cannot overshoot
                $delta = max(-1.0, min(1.0, $delta));
                $theta[$i] += $delta;
                $largest = max($largest, abs($delta));
            }

            if ($largest < 1e-7) {
                break;
            }
        }

        return array_values($theta);
    }

    /**
     * @param list<float> $values
     * @param list<string> $terms
     * @return non-empty-array<string, float>
     */
    private static function named(array $values, array $terms): array
    {
        $named = ['intercept' => round($values[0] ?? 0.0, 6)];

        foreach ($terms as $index => $term) {
            $named[$term] = round($values[$index + 1] ?? 0.0, 6);
        }

        return $named;
    }

    /**
     * @param list<array{0: float, 1: float, 2: PiecesGroup}> $results
     * @param list<array{0: float, 1: float}> $moments
     * @return list<array{0: float, 1: float, 2: PiecesGroup}> the last known ones, oldest first
     */
    private static function known(array $results, array $moments, float $solved, float $tracked): array
    {
        $known = [];

        for ($i = count($results) - 1, $left = OwnRecord::RESULTS; $i >= 0 && $left > 0; $i--) {
            if ($moments[$i][1] <= $tracked && $moments[$i] < [$solved, $tracked]) {
                $known[] = $results[$i];
                $left--;
            }
        }

        return array_reverse($known);
    }

    /**
     * The days of the player's last results of any kind known before the solve, ascending.
     *
     * @param list<float> $activity
     * @return list<int>
     */
    private static function knownDays(array $activity, float $solved, float $tracked): array
    {
        [$low, $high] = [0, intdiv(count($activity), 2)];

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);

            if ([$activity[2 * $middle], $activity[2 * $middle + 1]] < [$solved, $tracked]) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        $days = [];

        for ($i = $low - 1; $i >= 0 && count($days) < OwnRecord::ACTIVITY; $i--) {
            if ($activity[2 * $i + 1] <= $tracked) {
                $days[] = OwnRecord::dayOf($activity[2 * $i]);
            }
        }

        return array_reverse($days);
    }
}
