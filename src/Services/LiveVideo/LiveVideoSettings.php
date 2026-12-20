<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

/**
 * Whether the online competitions have live video (docs/features/online-competitions/venue.md §2): exactly when the
 * settings of Cloudflare RealtimeKit are complete (RealtimeKitSettings) - otherwise every video endpoint answers 409
 * `video_unavailable` and no page shows video. Nothing else switches it: LIVE_VIDEO_PROVIDER and the LIVEKIT_* variables
 * of releases before 2026-12-20 are not read, whatever a server still has in them.
 *
 * What asks "is there video?" asks here, never RealtimeKitSettings - the one place that would choose, should another
 * provider (Cloudflare's own Realtime SFU, venue.md §2.5) ever stand in.
 */
final readonly class LiveVideoSettings
{
    public function __construct(
        private RealtimeKitSettings $realtimeKitSettings,
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->realtimeKitSettings->isAvailable();
    }
}
