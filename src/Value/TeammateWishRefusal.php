<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/** Why nobody can be asked for on a place of a pair or team - nothing changed. The page says who it was about, never the exception */
enum TeammateWishRefusal: string
{
    // Not in a pair or team of that round (any more)
    case NotInTeam = 'not_in_team';
    // The round has begun or has results, or the last day for changes is over
    case Closed = 'closed';
    case NameMissing = 'name_missing';
    case NameInvalid = 'name_invalid';
    case NameTooLong = 'name_too_long';
    // The organisers filled the last place meanwhile
    case Taken = 'taken';
    // Somebody is asked for on every free place
    case AllAskedFor = 'all_asked_for';
    case AlreadyIn = 'already_in';
    // The organisers said no to this account
    case Declined = 'declined';

    public function message(): string
    {
        return 'registration_teammate.refusal.' . $this->value;
    }
}
