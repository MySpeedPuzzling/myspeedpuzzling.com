<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who carries the live video of the online competitions (docs/features/online-competitions/venue.md §2). Every video key
 * answer names it and the page loads the adapter of that name (assets/online/live_session.js) - a page opened before a
 * release never hands its key to the wrong one. One today; Cloudflare's own Realtime SFU would be a second case here.
 */
enum LiveVideoProvider: string
{
    case RealtimeKit = 'realtimekit';
}
