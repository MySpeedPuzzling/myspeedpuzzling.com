<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * "Remove" a giveaway (docs/features/online-competitions/venue-parts.md §6): one that never drew is deleted; one that
 * drew leaves every page but stays in the hosts' history - nobody can draw again unseen.
 */
readonly final class RemoveOnlineGiveaway implements SerializedByLock
{
    public function __construct(
        public string $giveawayId,
        public string $competitionId,
        public string $hostPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
