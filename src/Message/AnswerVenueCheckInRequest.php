<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * A host answers a check-in waiting at the online venue (docs/features/online-competitions/venue.md §3). Yes
 * ($accept) with $participantId = let them in as that participant of the event, null = as a new person; for "I'm playing
 * instead of …" $participantId = the person they replace (null: the one the request matched), unless $asNewPerson - then
 * they come in as a new person and replace nobody (nobody of that name, or nothing left to hand over). $shownName = the name
 * a new participant gets instead of the typed one - asked for when somebody at the event has the typed one already (a
 * surname, a city: venue-parts.md §9). The partners the request named (venue-parts.md §9) come in with them unless
 * $withoutPartners: $partners = who each one is - round id => per named partner a participant's id, or VenueTeamPlanner's
 * NEW_PERSON / NOBODY (nothing said = the one clear answer), $partnerNames = what a new one is called. The handler answers
 * VenueCheckInAnswer. Serialised with every other participant write of the event.
 */
readonly final class AnswerVenueCheckInRequest implements SerializedByLock
{
    /**
     * @param list<string> $roundIds
     * @param array<string, array<int, string>> $partners
     * @param array<string, array<int, string>> $partnerNames
     * @param list<string> $together
     */
    public function __construct(
        // The event the caller was authorised on (ONLINE_ROUNDS_MANAGE)
        public string $competitionId,
        public string $requestId,
        public string $actingPlayerId,
        public bool $accept,
        public null|string $participantId = null,
        public bool $asNewPerson = false,
        // "I'm playing instead of …": the rounds the host ticked - the substitute takes these over, the original keeps the rest
        public array $roundIds = [],
        public null|string $shownName = null,
        public bool $withoutPartners = false,
        public array $partners = [],
        public array $partnerNames = [],
        // What the host confirmed about pairs/teams that play already (VenueTogetherQuestion::$key)
        public array $together = [],
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
