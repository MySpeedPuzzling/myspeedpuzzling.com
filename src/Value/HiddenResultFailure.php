<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why the release of a hidden result was refused - stored on the row (`failure`), shown to its owner in the "Hidden
 * for now" block with the way out.
 */
enum HiddenResultFailure: string
{
    // Somebody of the result holds a first try of the puzzle by now: "Show it as not a first try"
    case FirstTryTaken = 'first_try_taken';
    // Anything else the add handler refused for good (the puzzle is gone, a co-puzzler no longer possible, a link
    // refused): Change time or Delete
    case Refused = 'refused';
}
