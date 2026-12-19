<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * A winner's prize (docs/features/online-competitions/venue-parts.md §6 "Steps" 4, "Rules"): chosen by the winner on
 * their personal link (`participantId` = the link's participant, must be the winner's) or by a host for them
 * (`hostPlayerId`; ONLINE_ROUNDS_MANAGE checked by the controller). A host with `prizeId` null skips the winner's turn
 * ("skip ahead"). Under the event's participants lock: two winners tapping the last piece at once - one gets it, the
 * other is refused `gone` and sees what is left.
 */
readonly final class ChooseGiveawayPrize implements SerializedByLock
{
    public function __construct(
        public string $winnerId,
        public string $competitionId,
        public null|string $prizeId,
        public null|string $participantId = null,
        public null|string $hostPlayerId = null,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
