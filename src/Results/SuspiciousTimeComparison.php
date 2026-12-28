<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Services\SuspiciousTimes\SuspiciousTimeClassifier;
use SpeedPuzzling\Web\Value\PuzzlingType;

/**
 * A time raised as too slow among the other people's times on the same puzzle
 * (docs/features/suspicious-time-review.md, "Too slow: the others and the bar"): is the whole puzzle slow, or only this
 * time? Everything is of the people the reviewer may see.
 */
readonly final class SuspiciousTimeComparison
{
    /** Other people's lines beside the raised time, from the closest to what was expected of them to the furthest */
    public const int LINES = 5;

    /** "This slow too" - from here a time is far off its prediction */
    public const float FAR_SLOWER_FROM = SuspiciousTimeClassifier::SLOW_PREDICTION_RAISE_RATIO;

    /**
     * @param list<SuspiciousTimeCompared> $lines a few of the compared, the raised time in its place
     */
    private function __construct(
        public PuzzlingType $puzzlingType,
        public array $lines,
        // The other people with an expected time (no raised one) - and how many of them were far slower than it
        public int $compared,
        public int $farSlower,
        // Everybody with a counting time on the puzzle, when only some of them were read - null otherwise
        public null|int $outOf,
    ) {
    }

    /**
     * @param list<SuspiciousTimeCompared> $raised one line per raised person
     * @param list<SuspiciousTimeCompared> $people one line per person, the raised ones may be among them
     */
    public static function of(PuzzlingType $puzzlingType, array $raised, array $people, null|int $outOf, bool $withRaisedLines): self
    {
        $raisedPeople = array_flip(array_map(static fn (SuspiciousTimeCompared $line): string => $line->personId, $raised));
        $others = self::sorted(array_values(array_filter(
            $people,
            static fn (SuspiciousTimeCompared $line): bool => isset($raisedPeople[$line->personId]) === false,
        )));

        return new self(
            puzzlingType: $puzzlingType,
            lines: $others === [] ? [] : self::sorted([...self::spread($others), ...($withRaisedLines ? $raised : [])]),
            compared: count($others),
            farSlower: count(array_filter($others, static fn (SuspiciousTimeCompared $line): bool => $line->ratio() > self::FAR_SLOWER_FROM)),
            outOf: $outOf,
        );
    }

    /**
     * Evenly from the first to the last.
     *
     * @param non-empty-list<SuspiciousTimeCompared> $sorted
     * @return list<SuspiciousTimeCompared>
     */
    private static function spread(array $sorted): array
    {
        $last = count($sorted) - 1;

        if ($last < self::LINES) {
            return $sorted;
        }

        return array_map(
            static fn (int $step): SuspiciousTimeCompared => $sorted[(int) round($step * $last / (self::LINES - 1))],
            range(0, self::LINES - 1),
        );
    }

    /**
     * @param list<SuspiciousTimeCompared> $lines
     * @return list<SuspiciousTimeCompared>
     */
    private static function sorted(array $lines): array
    {
        usort($lines, static fn (SuspiciousTimeCompared $a, SuspiciousTimeCompared $b): int => [$a->ratio(), $a->seconds, $a->personId] <=> [$b->ratio(), $b->seconds, $b->personId]);

        return $lines;
    }
}
