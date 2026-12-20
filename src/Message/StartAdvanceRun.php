<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * "Start" of a solve recorded in advance (docs/features/online-competitions/venue-parts.md §7, step 3): the server's clock,
 * 10 seconds from now. Sent twice it is one start.
 */
readonly final class StartAdvanceRun implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public string $participantId,
        public string $runId,
        public string $deviceId,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
