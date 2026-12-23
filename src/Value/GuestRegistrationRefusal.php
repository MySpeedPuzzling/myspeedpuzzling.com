<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why something about a registration without an account was refused (docs/features/competitions-management/
 * registration.md "Without an account") - always before anything changed. The pages say `guest_registration.refusal.<value>`.
 */
enum GuestRegistrationRefusal: string
{
    // The organiser does not take registrations without an account (any more)
    case NotOffered = 'not_offered';
    case NameInvalid = 'name_invalid';
    case EmailInvalid = 'email_invalid';
    // Not confirmed in time
    case Expired = 'expired';
    // Not confirmed yet, removed by the organiser, or managed by an account now
    case NotYours = 'not_yours';
    // A result, or the organiser's own list - theirs to change
    case AskOrganiser = 'ask_organiser';
    // The last round given back ends the registration, and nobody said yes to that
    case EndsRegistration = 'ends_registration';
}
