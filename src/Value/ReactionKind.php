<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A reaction on a result (docs/features/home-feed/phase-3-reactions-share.md): 👏 applause, or ♡ "Want it" - the puzzle
 * went on the reactor's wishlist after seeing this result.
 */
enum ReactionKind: string
{
    case Applause = 'applause';
    case Want = 'want';
}
