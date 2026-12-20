<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * A host says who the partners of somebody are who is in at the online venue already (docs/features/online-competitions/
 * venue-parts.md §9): $requestId = their check-in, whose rounds wait for a word (OnlineCheckInRequest::$partnersToConfirm).
 * Yes ($accept): $partners = round id => per named partner a participant's id, or VenueTeamPlanner's NEW_PERSON / NOBODY,
 * $partnerNames = what a new one is called - as in AnswerVenueCheckInRequest. $roundIds = the rounds the host was asked about,
 * the others of the check-in wait on (null: all of them). No: they play with nobody yet. The handler
 * answers VenueCheckInAnswer. Serialised with every other participant write of the event.
 */
readonly final class ConfirmVenuePartners implements SerializedByLock
{
    /**
     * @param array<string, array<int, string>> $partners
     * @param array<string, array<int, string>> $partnerNames
     * @param null|list<string> $roundIds
     * @param list<string> $together
     */
    public function __construct(
        // The event the caller was authorised on (ONLINE_ROUNDS_MANAGE)
        public string $competitionId,
        public string $requestId,
        public bool $accept,
        public array $partners = [],
        public array $partnerNames = [],
        public null|array $roundIds = null,
        // What the host confirmed about pairs/teams that play already (VenueTogetherQuestion::$key)
        public array $together = [],
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
