<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * The person waiting at the online venue stops waiting ("Start over", docs/features/online-competitions/venue.md §3):
 * the check-in leaves the hosts' queue, so a later yes can never make a participant nobody holds. Only with the
 * waiting browser's secret. Serialised with the hosts' answers of the event.
 */
readonly final class WithdrawVenueCheckIn implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $waitToken,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
