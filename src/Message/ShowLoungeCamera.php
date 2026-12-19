<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * The person's "Camera" in the lounge of `scope` (docs/features/online-competitions/venue-parts.md §4 "As built: F2"):
 * they ask that the lounge may see their camera. `roundId` = the link's round (still solving there is refused),
 * `identity` = their id in the day's video rooms (null without video for them - refused `not_in_room`, both providers),
 * `deviceId` the device they ask from - it alone keeps the camera shown. The handler answers whether the camera is shown; under the lounge's lock.
 */
readonly final class ShowLoungeCamera implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $roundId,
        public string $participantId,
        public null|string $identity,
        public string $deviceId,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
