<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why a change of a registration by rounds was refused (docs/features/competitions-management/registration.md "Per
 * round") - always before anything changed. The pages say `round_registration.refusal.<value>`.
 */
enum RoundRegistrationRefusal: string
{
    // The event does not (any more) let people choose their rounds
    case NotByRound = 'not_by_round';
    // An action on the whole registration of an event that keeps places, payments and check-ins per round
    case ByRound = 'by_round';
    case NoRound = 'no_round';
    // Left out by the organiser, started or over, or not a round of the event
    case RoundNotOffered = 'round_not_offered';
    case DivisionMissing = 'division_missing';
    case DivisionUnknown = 'division_unknown';
    // Started, in a pair or team, with a result, or the organiser's own entry
    case CannotCancel = 'cannot_cancel';
    // A paid round is given back only on an explicit yes
    case Paid = 'paid';
    // Paid or checked in without a place in the round
    case NoPlace = 'no_place';
}
