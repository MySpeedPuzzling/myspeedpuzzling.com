<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where an invitation (StudioInvite) asks a finisher to (docs/features/online-competitions/venue-parts.md §3 "People on
 * the stage"):
 * - `studio`: the round's studio, the public broadcast - the phone leaves the hall for the studio's meeting;
 * - `stage`: the event day's stage - the guest stays in the hall, their voice is let in (LiveVideoVoice) and they stand
 *   in the stage's spotlight (OnlineStage). No studio key is ever given for it.
 *
 * Every reader of the studio asks for `studio` only (StudioInviteRepository), so a stage invitation never reaches the
 * studio's pages, keys or heartbeat.
 */
enum StudioPlace: string
{
    case Studio = 'studio';
    case Stage = 'stage';
}
