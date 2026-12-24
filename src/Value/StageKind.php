<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The two states of an event day's stage (docs/features/online-competitions/venue-parts.md §3 "Stage (A) and
 * Broadcast (B)"), one `online_stage` row each:
 * - `stage` (A): the Meet-like room - joining it is going on air; what it shows is derived at every read (the call, or a
 *   slide / a shared screen big), never chosen (StageOnAir::forStage());
 * - `broadcast` (B): the director's show - scenes, the Live wall, overlays, seats; on air by the director's own click
 *   (StageOnAir::of()). Exists only while the event's "Broadcast" switch is on (OnlineStageSettings).
 * Which act a kind takes: StageActPolicy.
 */
enum StageKind: string
{
    case Stage = 'stage';
    case Broadcast = 'broadcast';
}
