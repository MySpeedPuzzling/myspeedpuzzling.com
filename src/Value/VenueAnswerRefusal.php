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
    // The substitute's place: no round was ticked
    case NoRoundChosen = 'no_round_chosen';
    // None of the ticked rounds can be handed over any more (started, a result, or the substitute is in it themselves)
    case NothingToHandOver = 'nothing_to_hand_over';
    // The substitute is the person they replace
    case SamePerson = 'same_person';
    // A new person would have the name of somebody at the event already: what tells them apart is missing
    case NameTaken = 'name_taken';
    case NameTooLong = 'name_too_long';
    // A partner they named may be several people, or only a similar name: the host says who it is
    case PartnerNotChosen = 'partner_not_chosen';
    // The pair/team can not be made: a partner is in another one, it has no place left, or there is a result already
    case PartnerInATeam = 'partner_in_a_team';
    // A partner's phone holds an entry of its own in this round: never two entries in one pair/team
    case PartnerIsPlaying = 'partner_is_playing';
    // A page opened before the organiser took the person off the list
    case PersonGone = 'person_gone';
    // The event's door takes MySpeedPuzzling accounts only (VenueDoorPolicy::$accountRequired): no guest is let in
    case AccountRequired = 'account_required';
}
