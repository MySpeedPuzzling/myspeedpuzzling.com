<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * "Pair or team" in the registration of an event (registration.md "Own questions"): a question for each of these rounds - whoever plays
 * in two of them has two partners or teams to name
 */
readonly final class AddPairOrTeamQuestions implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        /** @var list<string> */
        public array $roundIds,
        public bool $asksPeople,
        public bool $asksTeamName,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
