<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\StageLock;

/**
 * The director removes a commentator seat (venue-parts.md §3 "As built: B" B3): the seat ends for good (`removedAt`) and
 * leaves the Broadcast's `on_air` of its day; its participant in the hall is deleted by the caller after the
 * transaction (BroadcastSeatKeys::removeFromHall()). Under the event's StageLock.
 */
readonly final class RemoveBroadcastSeat implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $seatId,
        public string $playerId,
    ) {
    }

    public function lockKey(): string
    {
        return StageLock::key($this->competitionId);
    }
}
