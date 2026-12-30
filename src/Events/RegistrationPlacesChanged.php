<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Events;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * At an event with own questions somebody got a place or left, or named somebody with an account or no longer does: whoever was named may
 * be told now, or no longer (TellNamedTeammates). Recorded by the rows themselves, so no way to a place is forgotten - registering, a waitlist that moves, the
 * organisers' sheet, an import.
 */
readonly final class RegistrationPlacesChanged implements DeduplicatedDomainEvent, SerializedByLock
{
    public function __construct(
        public string $competitionId,
    ) {
    }

    public function deduplicationKey(): string
    {
        return $this->competitionId;
    }

    /** In the worker: nobody is told twice */
    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
