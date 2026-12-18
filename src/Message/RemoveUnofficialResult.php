<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * A host takes an unofficial result out (venue-parts.md §5) - the row and its photo go
 */
readonly final class RemoveUnofficialResult implements SerializedByLock
{
    public function __construct(
        public string $resultId,
        public string $competitionId,
        public string $roundId,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
