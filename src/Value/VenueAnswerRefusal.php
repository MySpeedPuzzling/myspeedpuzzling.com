<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why a host's answer to a check-in changed nothing (AnswerVenueCheckInRequest)
 */
enum VenueAnswerRefusal: string
{
    // Answered already (by another host, or taken back)
    case NotPending = 'not_pending';
    // A guest is never let in as a participant linked to an account, nor a player as somebody else's
    case LinkedToAccount = 'linked_to_account';
    // The substitute's place: the person they replace has no round left that has not started for them
    case NothingToHandOver = 'nothing_to_hand_over';
    // The substitute is the person they replace
    case SamePerson = 'same_person';
}
