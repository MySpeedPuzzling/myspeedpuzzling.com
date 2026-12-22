<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What the organiser does with a registration by rounds (ManageRoundRegistration) - the values are the participants
 * sheet's action names.
 */
enum RoundRegistrationAction: string
{
    case GivePlace = 'promote';
    case GivePlaceAndMarkPaid = 'promoteAndMarkPaid';
    case MarkPaid = 'markPaid';
    case UnmarkPaid = 'unmarkPaid';
    case CheckIn = 'checkIn';
    case UndoCheckIn = 'undoCheckIn';

    public function givesPlace(): bool
    {
        return $this === self::GivePlace || $this === self::GivePlaceAndMarkPaid;
    }
}
