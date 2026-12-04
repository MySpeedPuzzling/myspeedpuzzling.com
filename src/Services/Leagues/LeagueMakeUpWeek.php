<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

/**
 * The week of a make-up cell (plan §3.2.2, J15, #29): the entry override's week when set; else, when the cell's puzzle
 * was a regular puzzle of exactly one earlier week of the division and is not among the regular puzzles of the round's
 * mapped week, that week; else the mapped week. Under rotation (every week holds the same pool) the puzzle never
 * decides, so the organiser maps make-ups by hand (the round or the entry).
 */
final class LeagueMakeUpWeek
{
    /**
     * @param array<string, int> $weekPositions week id => position
     * @param array<string, list<string>> $regularPuzzlesByWeek week id => puzzle ids of its regular rounds for the division
     */
    public static function of(string $mappedWeekId, null|string $overrideWeekId, null|string $puzzleId, array $weekPositions, array $regularPuzzlesByWeek): string
    {
        if ($overrideWeekId !== null && isset($weekPositions[$overrideWeekId])) {
            return $overrideWeekId;
        }

        if ($puzzleId === null) {
            return $mappedWeekId;
        }

        $puzzleId = strtolower($puzzleId);

        if (in_array($puzzleId, self::lower($regularPuzzlesByWeek[$mappedWeekId] ?? []), true)) {
            return $mappedWeekId;
        }

        $mappedPosition = $weekPositions[$mappedWeekId] ?? PHP_INT_MAX;
        $earlier = [];

        foreach ($regularPuzzlesByWeek as $weekId => $puzzleIds) {
            if (($weekPositions[$weekId] ?? PHP_INT_MAX) < $mappedPosition && in_array($puzzleId, self::lower($puzzleIds), true)) {
                $earlier[] = (string) $weekId;
            }
        }

        return count($earlier) === 1 ? $earlier[0] : $mappedWeekId;
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    private static function lower(array $ids): array
    {
        return array_map(strtolower(...), $ids);
    }
}
