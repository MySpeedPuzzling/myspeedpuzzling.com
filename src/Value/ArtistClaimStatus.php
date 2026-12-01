<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where a player's claim of an artist page (or request of a new one) stands (docs/features/artists/README.md "P6") -
 * an admin decides every one.
 */
enum ArtistClaimStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
