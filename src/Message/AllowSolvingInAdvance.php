<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\OnlineAdvanceAccess;

/**
 * "Can be solved in advance" of an online round (docs/features/online-competitions/venue-parts.md §7): who may, from which
 * day (the event's own day, `Y-m-d`, null = from now on) and how many may start. Serialised with the starts, so a limit is
 * never passed by two people at once.
 */
readonly final class AllowSolvingInAdvance implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
        public OnlineAdvanceAccess $access,
        public null|string $from,
        public null|int $limit,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
