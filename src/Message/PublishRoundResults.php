<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * Shows the round's official results on its public round page. The first publish of a round tells the players with a
 * finished result (OfficialRoundResultsPublished) - never again for the round. `competitionId` is the competition the
 * caller authorised; a round of another one is refused.
 */
readonly final class PublishRoundResults implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
    ) {
    }

    /**
     * Under the lock every official result write takes: the online automatic confirmation reads whether the results are
     * published before it withdraws a result (OnlineAutoConfirmation) - a publish waits for that write, never between
     */
    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
