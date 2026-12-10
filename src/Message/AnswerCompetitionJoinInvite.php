<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * The picked player's answer to a co-puzzler pick on the join link (docs/features/online-competitions/join-link.md D5):
 * accept = linked to the member row, decline = the name stays. $competitionId is the invite's event (checked by the
 * handler) - the lock of the event's participant writes.
 */
readonly final class AnswerCompetitionJoinInvite implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $inviteId,
        public string $playerId,
        public bool $accept,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
