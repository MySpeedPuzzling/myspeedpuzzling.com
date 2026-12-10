<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * The safety net of the automatic confirmation (docs/features/online-competitions/join-link.md §3.2): every
 * participant of the round whose finish is settled and who has no result yet gets it - for a tap whose own
 * AutoConfirmOnlineFinish was lost or came too early. Queued with a delay by OnlineRoundEndSafetyNet when the round's
 * clock will end (a start: at its time limit; "End now": at once) and when an organiser switches a started round to
 * automatic. Harmless at any other moment: only what is settled is confirmed.
 */
readonly final class AutoConfirmOnlineRound implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
