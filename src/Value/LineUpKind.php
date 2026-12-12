<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The tabs of the puzzle page's estimate card (Solo · Pair · Team, docs/features/pair-team-predictions/README.md D3)
 * and what "Estimates for" is set to on the lists (D4): a pair is 2 people, a team 3 or more.
 */
enum LineUpKind: string
{
    case Solo = 'solo';
    case Pair = 'pair';
    case Team = 'team';

    public static function ofSize(int $size): self
    {
        return match (true) {
            $size <= 1 => self::Solo,
            $size === 2 => self::Pair,
            default => self::Team,
        };
    }

    public static function fromQuery(mixed $value): null|self
    {
        return is_string($value) ? self::tryFrom($value) : null;
    }
}
