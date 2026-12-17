<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use SpeedPuzzling\Web\Services\LiveKit\LiveKitSettings;
use SpeedPuzzling\Web\Value\LiveVideoProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Whether the online competitions have live video, and through whom (docs/features/online-competitions/venue.md §2):
 * LIVE_VIDEO_PROVIDER = `livekit` (the default, also for an empty or unknown value) or `realtimekit`. Video is
 * available when the chosen provider's settings are complete (LiveKitSettings / RealtimeKitSettings) - otherwise every
 * video endpoint answers 409 `video_unavailable` and no page shows video, as with an empty LIVEKIT_* before.
 *
 * LiveKit's webhook keeps asking LiveKitSettings itself: it is LiveKit's own endpoint.
 */
final readonly class LiveVideoSettings
{
    public LiveVideoProvider $provider;

    public function __construct(
        private LiveKitSettings $liveKitSettings,
        private RealtimeKitSettings $realtimeKitSettings,
        #[Autowire(env: 'default::LIVE_VIDEO_PROVIDER')]
        null|string $provider = null,
    ) {
        $this->provider = LiveVideoProvider::tryFrom(strtolower(trim($provider ?? ''))) ?? LiveVideoProvider::LiveKit;
    }

    public function isAvailable(): bool
    {
        return match ($this->provider) {
            LiveVideoProvider::LiveKit => $this->liveKitSettings->isAvailable(),
            LiveVideoProvider::RealtimeKit => $this->realtimeKitSettings->isAvailable(),
        };
    }

    public function isRealtimeKit(): bool
    {
        return $this->provider === LiveVideoProvider::RealtimeKit;
    }
}
