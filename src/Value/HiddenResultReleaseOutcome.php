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
    // Not now: not due, or a passing error - the next sweep tries again
    case StillWaiting = 'still_waiting';
    // Due, but a competition still keeps the puzzle secret (docs/features/hidden-results.md §8): shown on the first
    // try after the reveal - quietly, nobody is told anything
    case WaitingForReveal = 'waiting_for_reveal';
    // Refused for good - the owner was told
    case NeedsAttention = 'needs_attention';
    // No such waiting row (released or deleted meanwhile, or not due and not asked for)
    case Nothing = 'nothing';
}
