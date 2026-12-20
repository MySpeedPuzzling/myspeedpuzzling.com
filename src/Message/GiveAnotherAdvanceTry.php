<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * A host gives another try at a solve recorded in advance (docs/features/online-competitions/venue-parts.md §7 "One try") -
 * the run before stays on the hosts' page.
 */
readonly final class GiveAnotherAdvanceTry implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public string $runId,
        public string $actingPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
