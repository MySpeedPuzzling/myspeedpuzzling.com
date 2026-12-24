<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\StageLock;

/**
 * A new program link for OBS in place of the old one (venue-parts.md §3 "As built: A0"): the old one is dead at once.
 * Carries only the hash of the new token (BroadcastLinkToken) - the token itself is shown once by the caller and never
 * stored. Refused while the Broadcast is off (StageRefusal::BroadcastOff).
 */
readonly final class RegenerateProgramToken implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $playerId,
        public string $tokenHash,
    ) {
    }

    public function lockKey(): string
    {
        return StageLock::key($this->competitionId);
    }
}
