<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A name typed at the private address for solving in advance (OnlineAdvanceRequest)
 */
enum OnlineAdvanceRequestStatus: string
{
    case Pending = 'pending';
    case Admitted = 'admitted';
    case Declined = 'declined';
}
