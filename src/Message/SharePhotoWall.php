<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * "Share my photos" (docs/features/galleries.md §4.1, A): creates the player's photo wall shared by link, or shares it
 * again - with a new link unless `$reuseOldLink` after a stop. A private player shares only after the warning
 * (`$privateOwnerConfirmed`); a link they shared before turning private is confirmed by the same message (Paused).
 * Locked per owner: a double tap never reaches the one-wall index (custom_gallery_one_photo_wall) as a 500.
 */
readonly final class SharePhotoWall implements SerializedByLock
{
    public function __construct(
        public string $playerId,
        public bool $privateOwnerConfirmed = false,
        public bool $reuseOldLink = false,
    ) {
    }

    public function lockKey(): string
    {
        return 'gallery-owner-' . strtolower($this->playerId);
    }
}
