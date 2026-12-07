<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventPhotos;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Whether event photos are on (docs/features/feature_flags.md "EVENT_PHOTOS", "EVENT_COMMUNITY_UPLOADS"): the event
 * Photos card and pages with Official uploads, and - only together with them - Community uploads by any signed-in
 * player. Community uploads have a switch of their own: a brake on what players upload that keeps the shared finishes
 * and the Official photos. Both off by default (docs/features/galleries.md D14).
 */
readonly final class EventPhotosFeature
{
    public function __construct(
        #[Autowire(param: 'eventPhotos')]
        private bool $enabled,
        #[Autowire(param: 'eventCommunityUploads')]
        private bool $communityUploadsEnabled,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function areCommunityUploadsEnabled(): bool
    {
        return $this->enabled && $this->communityUploadsEnabled;
    }
}
