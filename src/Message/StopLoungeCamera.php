<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * A host's "Stop camera" in the lounge of `scope` (venue-parts.md §4 "As built: F2"): the lounge stops seeing the
 * person's camera, and their own "Camera" is refused until a host allows it again (AllowLoungeCamera). The round's
 * puzzle camera to the hosts is not touched. Logged; under the lounge's lock.
 */
readonly final class StopLoungeCamera implements SerializedByLock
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
