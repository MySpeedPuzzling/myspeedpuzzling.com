<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The lounge's chat (docs/features/online-competitions/venue-parts.md §4 "Chat"): open = one message per 2 s per person,
 * slow = one per 30 s, closed = hosts only.
 */
enum OnlineLoungeChat: string
{
    case Open = 'open';
    case Slow = 'slow';
    case Closed = 'closed';

    /**
     * How long a person waits between two messages - null: they may not write
     */
    public function secondsBetween(): null|int
    {
        return match ($this) {
            self::Open => 2,
            self::Slow => 30,
            self::Closed => null,
        };
    }
}
