<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * The person asks for the code of their box picture (docs/features/online-competitions/venue-parts.md §7, step 2): the run
 * is made - or the one still being prepared is answered again, with a new code once the old one is no proof of the day any
 * more. The try begins with StartAdvanceRun.
 */
readonly final class PrepareAdvanceRun implements SerializedByLock
{
    public function __construct(
        public string $runId,
        public string $competitionId,
        public string $roundId,
        public string $participantId,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
