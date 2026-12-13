<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Group;

use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\TasteFitter;
use SpeedPuzzling\Web\Value\GroupCorrection;

/**
 * Fits model v3's correction (GroupCorrection) on v2's sequential residuals - the pattern of the solo candidate's v9
 * (CandidateModelFitter::fitRepeatCorrection()): a Huber fit (δ DELTA, residuals clipped at ±RESIDUAL_CLIP) of the
 * continuous terms, backfitted BACKFIT_ROUNDS times with one offset set per "brand|size class" shrunk toward 0
 * (Σ h r ÷ (Σ h + κ), h = the Huber weight), κ chosen on the fit window's newest quarter (offsets from the older three
 * quarters, the least Huber loss of KAPPA_GRID). Pure.
 */
final class GroupCorrectionFitter
{
    public const float DELTA = 0.15;
    public const float RESIDUAL_CLIP = 1.0;
    public const int BACKFIT_ROUNDS = 3;
    /** @var list<int> */
    public const array KAPPA_GRID = [3, 10, 30, 50, 100, 300, 1000];
    public const int MINIMUM_OFFSET_SAMPLES = 20;
    /** Fewer residuals than this: no correction (v3 = v2) */
    public const int MINIMUM_ROWS = 500;
    public const int MAX_ITERATIONS = 30;
    public const float RIDGE = 0.001;
    private const float CONVERGED = 1e-7;

    /**
     * @param list<string> $terms the switched-on terms, in the order of the design's columns after the intercept
     * @param list<list<float>> $design per residual [1, the terms' values…]
     * @param list<float> $residuals v2's log residuals (ln actual − ln t̂₂)
     * @param list<null|string> $groups per residual its offset key (null = none)
     * @param list<float> $solved per residual its solve (epoch seconds) - the newest quarter chooses κ
     */
    public function fit(array $terms, array $design, array $residuals, array $groups, array $solved, bool $withOffsets): null|GroupCorrection
    {
        $count = count($residuals);

        if ($count < self::MINIMUM_ROWS) {
            return null;
        }

        $targets = array_map(static fn (float $residual): float => max(-self::RESIDUAL_CLIP, min(self::RESIDUAL_CLIP, $residual)), $residuals);
        $groupIndex = [];
        $groupOf = [];

        foreach ($groups as $group) {
            $groupOf[] = $group === null ? -1 : ($groupIndex[$group] ??= count($groupIndex));
        }

        $sortedSolved = $solved;
        sort($sortedSolved);
        $holdoutFrom = $sortedSolved[(int) floor(0.75 * ($count - 1))];
        unset($sortedSolved);

        $offsets = array_fill(0, count($groupIndex), 0.0);
        $kappa = null;
        $beta = [];
        $iterations = 0;

        for ($round = 0; $round < self::BACKFIT_ROUNDS; $round++) {
            $adjusted = [];

            foreach ($targets as $n => $target) {
                $adjusted[] = $target - ($groupOf[$n] >= 0 ? $offsets[$groupOf[$n]] : 0.0);
            }

            [$beta, $used] = self::huber($design, $adjusted, $beta);
            $iterations += $used;
            unset($adjusted);

            if (!$withOffsets || $groupIndex === []) {
                break;
            }

            $rest = [];

            foreach ($targets as $n => $target) {
                $rest[] = $target - self::dot($design[$n], $beta);
            }

            $kappa ??= self::kappa($rest, $groupOf, $solved, $holdoutFrom, count($groupIndex));
            $offsets = self::shrunkOffsets($rest, $groupOf, count($groupIndex), $kappa, null);
            unset($rest);
        }

        $coefficients = [GroupCorrection::INTERCEPT => round($beta[0] ?? 0.0, 6)];

        foreach ($terms as $index => $term) {
            $coefficients[$term] = round($beta[$index + 1] ?? 0.0, 6);
        }

        $stored = [];

        if ($withOffsets) {
            foreach ($groupIndex as $group => $index) {
                if (abs($offsets[$index]) >= 0.0005) {
                    $stored[$group] = round($offsets[$index], 5);
                }
            }

            ksort($stored);
        }

        return new GroupCorrection($coefficients, $stored, [
            'correction_rows' => $count,
            'correction_terms' => count($terms),
            'correction_iterations' => $iterations,
            'correction_offsets' => count($stored),
            'correction_offset_kappa' => $kappa ?? '-',
        ]);
    }

    /**
     * Huber regression by iteratively reweighted least squares, a tiny ridge on every coefficient but the intercept;
     * stops when no coefficient moves by more than CONVERGED.
     *
     * @param list<list<float>> $design
     * @param list<float> $targets
     * @param list<float> $start
     * @return array{0: list<float>, 1: int} the coefficients, iterations used
     */
    public static function huber(array $design, array $targets, array $start = []): array
    {
        $size = count($design[0] ?? []);
        $beta = $start !== [] ? $start : array_fill(0, $size, 0.0);
        $weights = [];

        foreach ($design as $n => $row) {
            $weights[] = $start !== [] ? self::huberWeight($targets[$n] - self::dot($row, $beta)) : 1.0;
        }

        for ($iteration = 1; $iteration <= self::MAX_ITERATIONS; $iteration++) {
            $gram = array_fill(0, $size, array_fill(0, $size, 0.0));
            $moment = array_fill(0, $size, 0.0);

            foreach ($design as $n => $row) {
                $w = $weights[$n];
                $wy = $w * $targets[$n];

                for ($i = 0; $i < $size; $i++) {
                    $wx = $w * $row[$i];
                    $moment[$i] += $row[$i] * $wy;
                    $gramRow = &$gram[$i];

                    for ($j = $i; $j < $size; $j++) {
                        $gramRow[$j] += $wx * $row[$j];
                    }

                    unset($gramRow);
                }
            }

            for ($i = 0; $i < $size; $i++) {
                for ($j = 0; $j < $i; $j++) {
                    $gram[$i][$j] = $gram[$j][$i];
                }

                if ($i > 0) {
                    $gram[$i][$i] += self::RIDGE;
                }
            }

            $next = TasteFitter::solve($gram, $moment);
            $moved = 0.0;

            foreach ($next as $i => $value) {
                $moved = max($moved, abs($value - ($beta[$i] ?? 0.0)));
            }

            $beta = $next;

            foreach ($design as $n => $row) {
                $weights[$n] = self::huberWeight($targets[$n] - self::dot($row, $beta));
            }

            if ($moved < self::CONVERGED) {
                return [$beta, $iteration];
            }
        }

        return [$beta, self::MAX_ITERATIONS];
    }

    /**
     * @param list<float> $row
     * @param list<float> $beta
     */
    private static function dot(array $row, array $beta): float
    {
        $value = 0.0;

        foreach ($row as $i => $x) {
            $value += $x * ($beta[$i] ?? 0.0);
        }

        return $value;
    }

    private static function huberWeight(float $residual): float
    {
        $absolute = abs($residual);

        return $absolute <= self::DELTA ? 1.0 : self::DELTA / $absolute;
    }

    /**
     * @param list<float> $residuals
     * @param list<int> $groupOf
     * @param list<float> $solved
     */
    private static function kappa(array $residuals, array $groupOf, array $solved, float $holdoutFrom, int $groups): float
    {
        $best = null;
        $bestKappa = (float) self::KAPPA_GRID[0];

        foreach (self::KAPPA_GRID as $kappa) {
            $offsets = self::shrunkOffsets($residuals, $groupOf, $groups, (float) $kappa, static fn (int $n): bool => $solved[$n] < $holdoutFrom);
            $loss = 0.0;

            foreach ($residuals as $n => $residual) {
                if ($solved[$n] < $holdoutFrom) {
                    continue;
                }

                $error = abs($residual - ($groupOf[$n] >= 0 ? $offsets[$groupOf[$n]] : 0.0));
                $loss += $error <= self::DELTA ? 0.5 * $error ** 2 : self::DELTA * ($error - 0.5 * self::DELTA);
            }

            if ($best === null || $loss < $best) {
                [$best, $bestKappa] = [$loss, (float) $kappa];
            }
        }

        return $bestKappa;
    }

    /**
     * @param list<float> $residuals
     * @param list<int> $groupOf
     * @param null|\Closure(int): bool $include
     * @return list<float>
     */
    private static function shrunkOffsets(array $residuals, array $groupOf, int $groups, float $kappa, null|\Closure $include): array
    {
        $sums = array_fill(0, $groups, 0.0);
        $weightSums = array_fill(0, $groups, 0.0);
        $counts = array_fill(0, $groups, 0);

        foreach ($residuals as $n => $residual) {
            $group = $groupOf[$n];

            if ($group < 0 || ($include !== null && !$include($n))) {
                continue;
            }

            $weight = self::huberWeight($residual);
            $sums[$group] += $weight * $residual;
            $weightSums[$group] += $weight;
            $counts[$group]++;
        }

        $offsets = [];

        foreach ($sums as $group => $sum) {
            $offsets[] = $counts[$group] >= self::MINIMUM_OFFSET_SAMPLES ? $sum / ($weightSums[$group] + $kappa) : 0.0;
        }

        return $offsets;
    }
}
