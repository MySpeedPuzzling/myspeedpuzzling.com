<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * "Hide gallery" in the moderation dashboard (docs/features/galleries.md §4.3): its words broke the rules - the gallery
 * answers the one 404 for everybody but its owner, who sees a banner and keeps it (no deletion; a new edit does not
 * unhide it, an admin does: ShowGalleryAgainByModerators). Leaves the report pending - the admin resolves it, as for a
 * removed photo.
 */
readonly final class HideGalleryByModerators implements SerializedByLock
{
    public function __construct(
        public string $galleryId,
        public string $adminId,
        public null|string $reason = null,
    ) {
    }

    public function lockKey(): string
    {
        return 'gallery-' . strtolower($this->galleryId);
    }
}
