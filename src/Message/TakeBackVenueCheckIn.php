<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * A host takes a wrong check-in back (docs/features/online-competitions/venue.md §3): the participant gets a new
 * personal link, their check-in empties, open pages of the old link stop - and the next check-in with their name needs
 * a host. The handler answers the token it replaced (null: none). Serialised with every other participant write.
 */
readonly final class TakeBackVenueCheckIn implements SerializedByLock
{
    public function __construct(
        // The event the caller was authorised on (ONLINE_ROUNDS_MANAGE)
        public string $competitionId,
        public string $participantId,
        public string $actingPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
