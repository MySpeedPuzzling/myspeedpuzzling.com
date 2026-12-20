<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunLock;

/**
 * "Send" of a solve recorded in advance (docs/features/online-competitions/venue-parts.md §7, step 5): what the server read
 * from the events is what is sent - never a time the page says.
 */
readonly final class SendAdvanceRun implements SerializedByLocks
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public string $participantId,
        public string $runId,
        public null|string $note = null,
        // "Was this your first try?" - null: not answered
        public null|bool $firstTry = null,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }

    public function moreLockKeys(): array
    {
        return [OnlineAdvanceRunLock::key($this->runId)];
    }
}
