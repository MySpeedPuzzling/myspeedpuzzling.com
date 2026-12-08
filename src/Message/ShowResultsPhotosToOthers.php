<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * "Show these photos to others?" → Show them (docs/features/galleries.md §4.1 "The prompt"): switches "Show to others"
 * on for the owner's own tracked finishes of this album that have it off - nothing else. The handler derives them
 * itself (GalleryShareReadiness group a), never from ids a browser sent: never a teammate's result, never a result of
 * another gallery.
 */
readonly final class ShowResultsPhotosToOthers implements SerializedByLock
{
    public function __construct(
        public string $playerId,
        public string $galleryId,
    ) {
    }

    public function lockKey(): string
    {
        return 'gallery-' . strtolower($this->galleryId);
    }
}
