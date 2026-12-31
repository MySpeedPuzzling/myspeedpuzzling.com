<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * "Send 6 e-mails": the organiser asks the people they saw in the window for the answers that are missing
 * (docs/features/competitions-management/registration.md "Asking by e-mail"). Nobody is added to them; who answered meanwhile is left
 * out. Returns how many were asked.
 */
readonly final class AskForMissingAnswers implements SerializedByLock
{
    /**
     * @param list<string> $participantIds
     */
    public function __construct(
        public string $competitionId,
        public array $participantIds,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
