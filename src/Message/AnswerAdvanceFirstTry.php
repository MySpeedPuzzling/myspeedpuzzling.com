<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunLock;

/**
 * "Was this your first try?" of a solve recorded in advance, answered or changed after it was sent (docs/features/
 * online-competitions/venue-parts.md §7) - with the sending itself it is SendAdvanceRun::$firstTry
 */
readonly final class AnswerAdvanceFirstTry implements SerializedByLocks
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public string $participantId,
        public string $runId,
        public bool $firstTry,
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
