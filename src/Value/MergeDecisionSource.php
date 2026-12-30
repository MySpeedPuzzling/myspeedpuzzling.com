<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

enum MergeDecisionSource: string
{
    case AdminUi = 'admin_ui';
    case InternalApi = 'internal_api';
    // The player who had just added the puzzle said it is one that was here already (JustAddedPuzzle) - no moderator's
    // decision, and no karma
    case JustAdded = 'just_added';
    // Nobody decided: the application closed an outdated request (OutdatedPuzzleRequests)
    case Automatic = 'automatic';
}
