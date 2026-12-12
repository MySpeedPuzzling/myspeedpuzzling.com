<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What one attempt to release a hidden result did (ReleaseHiddenResultHandler's answer).
 */
enum HiddenResultReleaseOutcome: string
{
    // Saved as a result (or found saved already) - the waiting row is gone
    case Released = 'released';
    // Not now: a secret puzzle not revealed yet, or a passing error - the next sweep tries again
    case StillWaiting = 'still_waiting';
    // Refused for good - the owner was told
    case NeedsAttention = 'needs_attention';
    // No such waiting row (released or deleted meanwhile, or not due and not asked for)
    case Nothing = 'nothing';
}
