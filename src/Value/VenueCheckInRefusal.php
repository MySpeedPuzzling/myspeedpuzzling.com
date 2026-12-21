<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why a check-in at the online venue let nobody in and asked nobody (CheckInToVenue) - thrown before anything changed
 */
enum VenueCheckInRefusal: string
{
    // A wrong passcode or a closed venue - one answer for both (venue.md §3): a guess never learns which
    case Door = 'door';
    // The event is not one the venue checks people in to now
    case NotNow = 'not_now';
    case NameMissing = 'name_missing';
    case NameTooLong = 'name_too_long';
    // A partner named for a pair or team round (venue-parts.md §9) - about what was typed only, never about the list:
    // their own name, one name twice, a name or the pair's/team's name too long
    case PartnerIsYou = 'partner_is_you';
    case PartnerTwice = 'partner_twice';
    case PartnerNameTooLong = 'partner_name_too_long';
    case TeamNameTooLong = 'team_name_too_long';
    // The second request of a check-in (CheckInToVenue::$repeatOnly) found nothing it may repeat any more
    case Expired = 'expired';
    // The door takes MySpeedPuzzling accounts only (VenueDoorPolicy::$accountRequired) - a guest signs in
    case AccountRequired = 'account_required';
    // The door takes only the organiser's list (VenueDoorWho::ListOnly) and nobody of that name is on it - a neutral
    // line, nobody is asked
    case NotOnList = 'not_on_list';
    // A new participant at an open door (anyone with the address) over the join link's own limits - per address, per event
    case TooMany = 'too_many';
}
