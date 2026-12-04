<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Sides;

use SpeedPuzzling\Web\Results\League\LeagueGroupRow;
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Value\League\LeagueCellStatus;

/**
 * What the side rules share: the sides taking part (a team in the division table), their week scores from the week
 * values of their K best teams of each week, and the ranking of side scores (equal scores share a place, sides
 * without a score last, in the sides' order).
 */
final readonly class LeagueSideScores
{
    /**
     * @param array<string, string> $sideOfTeam
     * @param list<string> $sideIds
     *
     * @return array<string, bool> side id => true for every side with a team in the table, in the sides' order - a side
     *                             without one (e.g. of the other division) takes no part and gets no row
     */
    public static function present(LeagueTable $table, array $sideOfTeam, array $sideIds): array
    {
        $present = array_fill_keys($sideIds, false);

        foreach ($table->rows as $row) {
            $sideId = $sideOfTeam[$row->entrantId] ?? null;

            if ($sideId !== null && array_key_exists($sideId, $present)) {
                $present[$sideId] = true;
            }
        }

        return array_filter($present);
    }

    /**
     * The weeks of the table that count now (a cell other than "not counted" in some row), in order.
     *
     * @return list<string>
     */
    public static function countedWeekIds(LeagueTable $table): array
    {
        $weekIds = [];

        foreach ($table->rows as $row) {
            foreach ($row->cells as $weekId => $cell) {
                if ($cell->status !== LeagueCellStatus::NotCounted) {
                    $weekIds[(string) $weekId] = true;
                }
            }
        }

        $order = array_keys($table->rows[0]->cells ?? []);

        return array_values(array_filter(array_map(strval(...), $order), static fn (string $weekId): bool => isset($weekIds[$weekId])));
    }

    /**
     * Each taking-part side's score per counted week: the mean of the week values of its K best teams that week (rounded);
     * null = fewer than K values.
     *
     * @param array<string, string> $sideOfTeam
     * @param array<string, bool> $present
     *
     * @return array<string, array<string, null|int>> side id => week id => score
     */
    public static function weekScores(LeagueTable $table, array $sideOfTeam, array $present, int $k, bool $lowerIsBetter): array
    {
        $scores = [];

        foreach (self::countedWeekIds($table) as $weekId) {
            $values = [];

            foreach ($table->rows as $row) {
                $sideId = $sideOfTeam[$row->entrantId] ?? null;
                $value = ($row->cells[$weekId] ?? null)?->value;

                if ($sideId !== null && ($present[$sideId] ?? false) && $value !== null) {
                    $values[$sideId][] = $value;
                }
            }

            foreach ($present as $sideId => $isPresent) {
                if ($isPresent === false) {
                    continue;
                }

                $sideValues = $values[$sideId] ?? [];

                if ($lowerIsBetter) {
                    sort($sideValues);
                } else {
                    rsort($sideValues);
                }

                $scores[$sideId][$weekId] = count($sideValues) < $k || $k < 1
                    ? null
                    : (int) round(array_sum(array_slice($sideValues, 0, $k)) / $k);
            }
        }

        return $scores;
    }

    /**
     * The sum of the totals of the first `$k` ranked rows of each side (table order); null = no ranked row.
     *
     * @param array<string, string> $sideOfTeam
     * @param array<string, bool> $present
     *
     * @return array<string, null|int>
     */
    public static function sumOfBest(LeagueTable $table, array $sideOfTeam, array $present, null|int $k): array
    {
        $ranked = [];

        foreach ($table->rows as $row) {
            $sideId = $sideOfTeam[$row->entrantId] ?? null;

            if ($sideId !== null && ($present[$sideId] ?? false) && $row->rank !== null && $row->total !== null) {
                $ranked[$sideId][] = $row;
            }
        }

        $sums = [];

        foreach ($present as $sideId => $isPresent) {
            $rows = $ranked[$sideId] ?? [];
            $sums[$sideId] = $isPresent === false || $rows === []
                ? null
                : array_sum(array_map(static fn (LeagueRow $row): int => (int) $row->total, $k === null ? $rows : array_slice($rows, 0, $k)));
        }

        return $sums;
    }

    /**
     * @param array<string, null|int> $totals side id => its score, in the sides' order
     * @param array<string, array<string, null|int>> $weeks side id => its score per week
     *
     * @return list<LeagueGroupRow> by rank (equal scores share it), sides without a score last
     */
    public static function ranked(array $totals, bool $lowerIsBetter, array $weeks = []): array
    {
        $withScore = array_filter($totals, static fn (null|int $score): bool => $score !== null);
        uasort($withScore, static fn (int $a, int $b): int => $lowerIsBetter ? $a <=> $b : $b <=> $a);
        $rows = [];
        $rank = 0;
        $previous = null;

        foreach ($withScore as $sideId => $score) {
            $position = count($rows) + 1;
            $rank = $score === $previous ? $rank : $position;
            $previous = $score;
            $rows[] = new LeagueGroupRow((string) $sideId, $rank, $score, $weeks[$sideId] ?? []);
        }

        foreach ($totals as $sideId => $score) {
            if ($score === null) {
                $rows[] = new LeagueGroupRow((string) $sideId, null, null, $weeks[$sideId] ?? []);
            }
        }

        return $rows;
    }
}
