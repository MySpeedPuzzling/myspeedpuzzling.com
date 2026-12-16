<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Recap;

use SpeedPuzzling\Web\Results\RecapTries;
use SpeedPuzzling\Web\Results\RecapTry;
use SpeedPuzzling\Web\Results\SolvedPuzzle;

/**
 * The player's tries of one puzzle side by side. A time that waits for verification has a bar and is compared with
 * nothing: it is no best, saves nothing and nothing is measured from it.
 */
final class RecapTriesBuilder
{
    /** The first, the fastest, the one before and this one */
    public const int SHOWN = 4;

    /**
     * @param array<SolvedPuzzle> $history the player's solo results of the puzzle, oldest first
     */
    public static function build(array $history, string $timeId): null|RecapTries
    {
        $timed = array_values(array_filter($history, static fn (SolvedPuzzle $result): bool => $result->time !== null && $result->time > 0));
        $current = array_find_key($timed, static fn (SolvedPuzzle $result): bool => $result->timeId === $timeId);

        if ($current === null || count($timed) < 2) {
            return null;
        }

        $compared = array_filter($timed, static fn (SolvedPuzzle $result): bool => !$result->suspicious);
        $longest = max(array_map(static fn (SolvedPuzzle $result): int => (int) $result->time, $timed));
        $best = $compared === [] ? null : min(array_map(static fn (SolvedPuzzle $result): int => (int) $result->time, $compared));
        $bestIndex = array_find_key($compared, static fn (SolvedPuzzle $result): bool => $result->time === $best);
        $before = array_find_key(array_reverse($compared, true), static fn (SolvedPuzzle $result, int $index): bool => $index < $current);
        $shown = count($timed) <= self::SHOWN ? array_keys($timed) : [0, $bestIndex, $before, $current];

        // Fewer than four different ones: the newest of the rest
        for ($index = count($timed) - 1; $index >= 0 && count(array_unique(array_filter($shown, is_int(...)))) < self::SHOWN; $index--) {
            $shown[] = $index;
        }

        $tries = [];
        $previous = null;

        foreach ($timed as $index => $result) {
            $seconds = (int) $result->time;
            $saved = $previous !== null && !$result->suspicious ? max(0, $previous - $seconds) : 0;

            $tries[] = new RecapTry(
                result: $result,
                seconds: $seconds,
                share: round($seconds / $longest * 100, 2),
                savedShare: round($saved / $longest * 100, 2),
                isCurrent: $index === $current,
                isBest: $index === $bestIndex,
                shownFirst: in_array($index, $shown, true),
            );

            if (!$result->suspicious) {
                $previous = $seconds;
            }
        }

        $own = (int) $timed[$current]->time;
        $first = array_key_first($compared);
        $isCompared = !$timed[$current]->suspicious;

        return new RecapTries(
            // What each saved was counted in the order they were solved
            tries: array_reverse($tries),
            fasterThanLast: $isCompared && $before !== null ? self::faster((int) $timed[$before]->time, $own) : null,
            fasterThanFirst: $isCompared && $first !== null && $first < $current ? self::faster((int) $timed[$first]->time, $own) : null,
        );
    }

    private static function faster(int $than, int $own): null|int
    {
        return $own < $than ? $than - $own : null;
    }
}
