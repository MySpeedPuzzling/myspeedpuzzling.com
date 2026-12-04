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
 */
final class CountBest
{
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
