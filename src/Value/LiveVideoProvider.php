<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who carries the live video of the online competitions (docs/features/online-competitions/venue.md §2): our own
 * LiveKit server (src/Services/LiveKit/, the default) or Cloudflare RealtimeKit (src/Services/LiveVideo/). Chosen by
 * LIVE_VIDEO_PROVIDER (LiveVideoSettings) until the go / no-go of venue.md §2.5; every video key answer names it, so the
 * page loads the matching adapter (assets/online/live_session.js).
 */
enum LiveVideoProvider: string
{
    case LiveKit = 'livekit';
    case RealtimeKit = 'realtimekit';
}
