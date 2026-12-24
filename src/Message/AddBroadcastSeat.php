<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\StageLock;

/**
 * The director adds a commentator seat to an event day's Broadcast (venue-parts.md §3 "As built: B" B3, design
 * stage-and-broadcast.md §4.2): a host's seat (`hostPlayerId`, their account; `label` optional - their public name by
 * default) or a seat by link (`label` such as "Anna - commentary", `tokenHash` = the hash of the link shown once). At
 * most OnlineBroadcastSeatRepository::MAX_SEATS_A_DAY a day, one per host a day, only while "Broadcast" is on - under
 * the event's StageLock, like every click of the Broadcast.
 */
readonly final class AddBroadcastSeat implements SerializedByLock
{
    public function __construct(
        public string $seatId,
        public string $competitionId,
        public string $scope,
        public string $playerId,
        public null|string $hostPlayerId,
        public null|string $label,
        public null|string $tokenHash,
    ) {
    }

    public function lockKey(): string
    {
        return StageLock::key($this->competitionId);
    }
}
