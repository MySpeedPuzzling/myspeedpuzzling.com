<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What copying a night's puzzles (RoundPuzzleSet) does to another night
 */
enum PuzzleCopyEffect: string
{
    // It has no puzzles yet
    case Fills = 'fills';
    // It has other puzzles: they go
    case Replaces = 'replaces';
    // It has the same puzzles in another order, with other labels or solved another way
    case Rearranges = 'rearranges';
    // It has exactly these already
    case Nothing = 'nothing';

    public static function of(RoundPuzzleSet $source, RoundPuzzleSet $night): self
    {
        return match (true) {
            $source->signature() === $night->signature() => self::Nothing,
            $night->puzzleIds === [] => self::Fills,
            $night->hasSamePuzzlesAs($source) => self::Rearranges,
            default => self::Replaces,
        };
    }
}
