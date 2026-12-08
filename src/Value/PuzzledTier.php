<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How much of a "Puzzled" story a year carries (docs/features/puzzled-2026.md, PLAN §3): the full story from 5 solves
 * (with a personality), a short one for 2-4, a single-solve one, and the community story for a year without a solve.
 */
enum PuzzledTier: string
{
    case Full = 'full';
    case Short = 'short';
    case Single = 'single';
    case Community = 'community';

    public const int FULL_FROM_SOLVES = 5;

    public static function fromSolves(int $solves): self
    {
        return match (true) {
            $solves >= self::FULL_FROM_SOLVES => self::Full,
            $solves >= 2 => self::Short,
            $solves === 1 => self::Single,
            default => self::Community,
        };
    }
}
