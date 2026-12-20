<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * "Send" of a solve recorded in advance (docs/features/online-competitions/venue-parts.md §7, step 5): what the server read
 * from the events is what is sent - never a time the page says.
 */
readonly final class SendAdvanceRun implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public string $participantId,
        public string $runId,
        public null|string $note = null,
        // Pictures the phone could not bring over, when the person sends without them
        public int $missingPictures = 0,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
