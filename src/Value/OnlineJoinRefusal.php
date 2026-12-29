<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why the join link refused a join (docs/features/online-competitions/join-link.md §3.4, JoinOnlineRound) - every
 * refusal is decided before anything changes. The page shows `online_join.refusal.<value>`: a friendly state page for the
 * link and round states, a line next to the field for the form's own mistakes (isAboutTheForm()).
 */
enum OnlineJoinRefusal: string
{
    // The link was switched off or a new one made - this one is dead
    case LinkOff = 'link_off';
    // The event is not online (an in-person event has no online timing)
    case NotOnline = 'not_online';
    // The round is not offered on the join link (any more), or not an online round of this event
    case RoundNotOpen = 'round_not_open';
    // The round's stopwatch started (D6 `at_start`)
    case JoiningClosed = 'joining_closed';
    // The round has ended - and nobody joins it any more to solve it offline (venue-parts.md §7)
    case RoundOver = 'round_over';
    // A managed registration outside its window
    case RegistrationClosed = 'registration_closed';
    // People choose their rounds and this one has no place left (registration.md "Per round")
    case RoundFull = 'round_full';
    // The joiner is already entered in the round - the page shows their link instead
    case AlreadyJoined = 'already_joined';
    // The organisation's venue door (venue.md §3 "As built: the door") asks for an account: a guest signs in first
    case AccountRequired = 'account_required';
    // The venue door lets only the people on the organiser's list in: nobody joins by the link
    case ListOnly = 'list_only';
    // The form's own mistakes
    case NameMissing = 'name_missing';
    case NameTooLong = 'name_too_long';
    case TooFewMembers = 'too_few_members';
    case TooManyMembers = 'too_many_members';
    case PickedTwice = 'picked_twice';
    case PickNotOffered = 'pick_not_offered';
    case PickAlreadyIn = 'pick_already_in';
    case TeamNameTooLong = 'team_name_too_long';
    case EmailInvalid = 'email_invalid';

    public function isAboutTheForm(): bool
    {
        return match ($this) {
            self::LinkOff, self::NotOnline, self::RoundNotOpen, self::JoiningClosed, self::RoundOver, self::RegistrationClosed, self::RoundFull, self::AlreadyJoined, self::AccountRequired, self::ListOnly => false,
            default => true,
        };
    }
}
