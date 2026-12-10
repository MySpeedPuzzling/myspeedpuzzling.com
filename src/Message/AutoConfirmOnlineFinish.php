<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * A participant's Finished tap or time-up report in a round whose results are recorded automatically
 * (docs/features/online-competitions/join-link.md D4, §3.2) - queued by RecordOnlineEntryEventsHandler on the async
 * transport with a delay (OnlineAutoConfirmTiming::DELAY_MS: the tap's undo window and a little more), handled under the
 * event's participants lock like every official result. Its handler checks everything again then - nothing is decided
 * when it is queued.
 */
readonly final class AutoConfirmOnlineFinish implements SerializedByLock
{
    public function __construct(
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
