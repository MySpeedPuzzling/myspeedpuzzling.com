<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantsSheet\Undo;

enum ApprovalUndoOutcome
{
    // Nothing of an approval: the plan does it, as every other change
    case NotAnApproval;
    // An approval of which nothing is kept (any more): the plan takes the link back, and says that a place stays where it is
    case NothingKept;
    case ChangedMeanwhile;
    case TakenBack;
}
