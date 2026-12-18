<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * The person turns their microphone off or lowers their hand in the lounge of `scope` (venue-parts.md §4) - their
 * place is free at once. Also when their Done was undone: they are solving again (ApiEventsController). Under the
 * lounge's lock.
 */
readonly final class StopSpeaking implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $participantId,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
