<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * "Count the best N" (leagues plan §3.1, J10) - the one selector of the scores that count, shared by an event standing
 * with `count_best` (StandingCalculator::sum()) and a league's weeks (LeagueCalculator). Pure and deterministic.
 *
 * Each score is `{index, value, finished, order}`: `index` = what the caller gets back, `value` = the score (seconds,
 * points, ...), `finished` = a finished round, `order` = its place in time (round position / week; a regular round
 * before a make-up). Sort key: under `finished_rounds_first` (default) finished before unfinished - a fast unfinished
 * score of a short-limit round never pushes out a finished one - then the value (ascending when `lowerIsBetter`, else
 * descending); under `total_only` the value only; then `order`, then `index`.
 *
 * `required()` - how many scores count while the season runs, by the drop timing (leagues J14): `at_end` = every
 * counted round until all M are counted, then min(N, M); `every_week` (plan review #6 option ii) = max(1, k − (M − N)),
 * at most k - the rounds that may still be dropped are spent first, a team that missed a week stays ranked. N ≥ M =
 * every counted round either way.
 */
final class CountBest
{
    /**
     * @param int $countBest N
     * @param int $counted the rounds (weeks) counted so far
     * @param int $total every round (week) of the standing, counted or not (M)
     */
    public static function required(int $countBest, int $counted, int $total, StandingDropTiming $timing = StandingDropTiming::AtEnd): int
    {
        if ($counted <= 0) {
            return 0;
        }

        if ($timing === StandingDropTiming::AtEnd) {
            return $counted < $total ? $counted : min($countBest, $counted);
        }

        return min($counted, max(1, $counted - max(0, $total - $countBest)));
    }

    /**
     * @param list<array{index: int, value: int, finished: bool, order: int}> $scores
     * @return list<int> the kept indices, in the order of `$scores` - all of them when `$n` ≥ their number, none for `$n` ≤ 0
     */
    public static function select(array $scores, int $n, bool $lowerIsBetter, StandingOrder $order = StandingOrder::FinishedRoundsFirst): array
    {
        if ($n <= 0) {
            return [];
        }

        if ($n >= count($scores)) {
            return array_column($scores, 'index');
        }

        $sorted = $scores;
        usort($sorted, static function (array $a, array $b) use ($lowerIsBetter, $order): int {
            if ($order === StandingOrder::FinishedRoundsFirst && $a['finished'] !== $b['finished']) {
                return $a['finished'] ? -1 : 1;
            }

            return ($lowerIsBetter ? $a['value'] <=> $b['value'] : $b['value'] <=> $a['value'])
                ?: $a['order'] <=> $b['order']
                ?: $a['index'] <=> $b['index'];
        });

        $kept = array_flip(array_column(array_slice($sorted, 0, $n), 'index'));

        return array_values(array_filter(array_column($scores, 'index'), static fn (int $index): bool => isset($kept[$index])));
    }
}
