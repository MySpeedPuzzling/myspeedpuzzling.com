<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * "Draw" (docs/features/online-competitions/venue-parts.md §6 "Steps" 3): `count` more winners of the giveaway, drawn
 * by the server under the event's participants lock from the pool as it is now (OnlineGiveawayPoolRule) - each draw
 * stored with its pool, its pick, the time and the host. The handler answers the new winners' ids.
 */
readonly final class DrawOnlineGiveaway implements SerializedByLock
{
    public const int MAX_COUNT = 50;

    public function __construct(
        public string $giveawayId,
        public string $competitionId,
        public string $hostPlayerId,
        public int $count,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
