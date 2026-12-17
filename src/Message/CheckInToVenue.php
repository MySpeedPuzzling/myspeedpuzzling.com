<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * A check-in at an organisation's online venue (docs/features/online-competitions/venue.md §3): the passcode, then a
 * typed name (a guest, $typedName) or one tap (a signed-in player, $playerId), for one of the events the venue checks
 * people in to now. $insteadOfName = "I'm playing instead of …" (always a request). $checkInId and $waitToken are made by
 * the caller: the id of the check-in's record, and the waiting browser's secret should the check-in need a host.
 * Serialised with every other participant write of the event. The handler answers VenueCheckInOutcome.
 */
readonly final class CheckInToVenue implements SerializedByLock
{
    public function __construct(
        public string $checkInId,
        public string $venueId,
        public string $competitionId,
        public string $passcode,
        public null|string $playerId,
        public null|string $typedName,
        public null|string $insteadOfName,
        public string $waitToken,
        // The language a personal link would be mailed in (the join's e-mail - none is asked here)
        public string $locale = 'en',
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
