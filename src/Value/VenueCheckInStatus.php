<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where a check-in to an online venue stands (OnlineCheckInRequest, docs/features/online-competitions/venue.md §3)
 */
enum VenueCheckInStatus: string
{
    // Waiting for a host
    case Pending = 'pending';
    // In at once: the passcode and an unambiguous name or account (no host asked)
    case Admitted = 'admitted';
    // A host said yes
    case Accepted = 'accepted';
    // A host said no
    case Declined = 'declined';
    // A host took a check-in back (wrong person) - the person got a new link
    case TakenBack = 'taken_back';
    // The person gave up waiting ("Start over" on the waiting page) - nobody decided anything
    case Withdrawn = 'withdrawn';

    /**
     * The person got in through it
     */
    public function isIn(): bool
    {
        return $this === self::Admitted || $this === self::Accepted;
    }
}
