<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/** Somebody asked for on a free place of a pair or team (CompetitionTeamWish), as the organisers' sheet has it */
enum TeamWishState: string
{
    case Waiting = 'waiting';
    // The person is in the pair or team
    case Added = 'added';
    // Never undone
    case Declined = 'declined';
}
