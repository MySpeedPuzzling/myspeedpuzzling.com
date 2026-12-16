<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Recap;

use SpeedPuzzling\Web\Results\RecapBoardColumn;
use SpeedPuzzling\Web\Results\RecapField;

/**
 * Puts a board's times on a line as stacks of dots. The slowest few would squeeze everybody else together: the line ends
 * before them and only says how many there are - unless the player is one of them, then it ends at the player.
 */
final class RecapFieldBuilder
{
    /** Below this many players a chart says less than the plain row of everybody */
    public const int FROM_PLAYERS = 5;

    /** Up to here the dots are big enough to be single people */
    private const int FEW_PLAYERS = 120;
    private const int COLUMNS_FOR_FEW = 40;
    public const int COLUMNS = 64;

    private const float SHOWN_SHARE = 0.955;
    public const int MAX_ROWS = 16;
    private const int MAX_TICKS = 5;
    private const array TICK_STEPS = [60, 120, 300, 600, 900, 1200, 1800, 3600, 7200, 10800, 18000, 36000];

    /**
     * @param list<int> $times ascending, the player's own among them
     */
    public static function build(array $times, int $own): null|RecapField
    {
        $total = count($times);

        if ($total < self::FROM_PLAYERS) {
            return null;
        }

        $last = max($times[(int) floor(($total - 1) * self::SHOWN_SHARE)], $own);
        // Some air on both sides, also where everybody has the same time
        $air = max(30.0, ($last - $times[0]) * 0.03);
        $from = max(0.0, $times[0] - $air);
        $to = $last + $air;
        $count = $total > self::FEW_PLAYERS ? self::COLUMNS : self::COLUMNS_FOR_FEW;
        $width = ($to - $from) / $count;
        $columnOf = static fn (int $time): int => min($count - 1, (int) floor(($time - $from) / $width));
        $players = array_fill(0, $count, 0);
        $later = 0;

        foreach ($times as $time) {
            if ($time > $last) {
                $later++;
            } else {
                $players[$columnOf($time)]++;
            }
        }

        $perDot = (int) ceil(max($players) / self::MAX_ROWS);
        $columns = [];

        foreach ($players as $index => $inColumn) {
            $columns[] = new RecapBoardColumn(
                fromSeconds: (int) round($from + $index * $width),
                toSeconds: (int) round($from + ($index + 1) * $width),
                players: $inColumn,
                hasPlayer: $columnOf($own) === $index,
            );
        }

        return new RecapField(
            columns: $columns,
            playersPerDot: $perDot,
            rows: (int) ceil(max($players) / $perDot),
            own: round(($columnOf($own) + 0.5) / $count * 100, 2),
            later: $later,
            ticks: self::ticks($from, $to),
        );
    }

    /**
     * @return list<array{seconds: int, left: float}>
     */
    private static function ticks(float $from, float $to): array
    {
        $step = array_find(self::TICK_STEPS, static fn (int $step): bool => ($to - $from) / $step <= self::MAX_TICKS)
            ?? (int) (ceil(($to - $from) / self::MAX_TICKS / 36000) * 36000);
        $ticks = [];

        for ($seconds = (int) ceil($from / $step) * $step; $seconds <= $to; $seconds += $step) {
            $left = ($seconds - $from) / ($to - $from) * 100;

            // A label at the very edge would stand half outside
            if ($seconds > 0 && $left >= 5 && $left <= 95) {
                $ticks[] = ['seconds' => $seconds, 'left' => round($left, 2)];
            }
        }

        return $ticks;
    }
}
