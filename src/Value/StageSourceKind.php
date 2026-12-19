<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What stands behind a source of the stage (docs/features/online-competitions/venue-parts.md §3 "Keep the door open",
 * rule 1): a participant of the event, a host (a player who may edit it) or - reserved, never written yet - a venue
 * camera with no person behind it (venue.md §2.7 "Reserved": the identity prefix `c:`).
 */
enum StageSourceKind: string
{
    case Participant = 'participant';
    case Host = 'host';
    // Reserved for a venue camera (Jan, 2026-12-19) - read, never written by this release
    case Camera = 'camera';
}
