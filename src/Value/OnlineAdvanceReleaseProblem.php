<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why an accepted run did not become an official result at the round's end (ReleaseAdvanceRuns) - said on the hosts'
 * page, who try again once they solved it. Nothing is ever overwritten.
 */
enum OnlineAdvanceReleaseProblem: string
{
    // Somebody entered another result of this entry meanwhile
    case OtherResult = 'other_result';
    // The results' own rules refuse it (the participant was removed, pieces that do not fit the puzzle)
    case Refused = 'refused';
}
