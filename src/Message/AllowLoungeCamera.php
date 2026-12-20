<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * A host lifts their "Stop camera" (venue-parts.md §4 "As built: F2"): the person may turn their camera on again
 * themselves - nothing is turned on for them. Logged; under the lounge's lock.
 */
readonly final class AllowLoungeCamera implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $participantId,
        public string $hostPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
