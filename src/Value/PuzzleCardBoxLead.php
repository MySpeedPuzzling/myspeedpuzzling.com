<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What the viewer's box on the puzzle's card says first (PuzzleCardBox)
 */
enum PuzzleCardBoxLead: string
{
    case OwnBest = 'own_best';
    case PairBest = 'pair_best';
    case TeamBest = 'team_best';
    case Waiting = 'waiting';
    case Likely = 'likely';
    case Community = 'community';
    case NoEstimate = 'no_estimate';
    case ForMembers = 'for_members';

    /**
     * A time of the viewer's own: the coral box
     */
    public function isOwnTime(): bool
    {
        return in_array($this, [self::OwnBest, self::PairBest, self::TeamBest, self::Waiting], true);
    }
}
