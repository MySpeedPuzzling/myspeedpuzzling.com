<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * Takes the round's official results off its public round page - nothing recorded changes, a later publish shows them
 * again (without telling the players a second time).
 */
readonly final class UnpublishRoundResults implements SerializedByLock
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
