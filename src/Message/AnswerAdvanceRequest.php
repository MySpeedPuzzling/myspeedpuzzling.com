<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * A host's answer to a name typed at the private address (docs/features/online-competitions/venue-parts.md §7): it is this
 * participant of the round, a new person, or no. A yes gives the permission and a personal link; the waiting page leads
 * there.
 */
readonly final class AnswerAdvanceRequest implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public string $requestId,
        public string $actingPlayerId,
        public bool $accept,
        // Who it is - null with a yes: a new person
        public null|string $participantId = null,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
