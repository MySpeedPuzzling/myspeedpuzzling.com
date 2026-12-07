<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The write half of RemoveResultPhoto: takes one photo off the result - the cover (the next photo becomes the cover)
 * or one of photos 2-5 (the others close up) - and records the moderation action. Under the same lock as the player's
 * own photos step (ArrangeResultPhotos), so a save of the form at that moment writes before or after it, never in
 * between. The handler answers the paths taken off (list<string>, empty when the photo was not there).
 */
readonly final class TakeResultPhotoOff implements SerializedByLock
{
    public function __construct(
        public string $solvingTimeId,
        public string $path,
        public string $adminId,
        public null|string $reason = null,
    ) {
    }

    public function lockKey(): string
    {
        return 'result-photos-' . strtolower($this->solvingTimeId);
    }
}
