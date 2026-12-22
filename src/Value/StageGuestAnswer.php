<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a person asked to the stage answers from their page (AnswerStageInvite, venue-parts.md §3 "People on the stage")
 */
enum StageGuestAnswer: string
{
    case Join = 'join';
    case Decline = 'decline';
    case Leave = 'leave';
}
