<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueTeamPlanner;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\VenueTeam;

/**
 * A check-in at an organisation's online venue (docs/features/online-competitions/venue.md §3): the passcode, then a
 * typed name (a guest, $typedName) or one tap (a signed-in player, $playerId), for one of the events the venue checks
 * people in to now. $insteadOfName = "I'm playing instead of …" (always a request). $checkInId and $waitToken are made by
 * the caller: the id of the check-in's record, and the secret of the form it was sent with - the waiting browser holds it
 * should the check-in need a host, and a second request of the same form (a double tap) is known by it and gets the outcome
 * of the first (VenueCheckInRepeat). $repeatOnly: that and nothing new - the caller left the robot check out for it.
 * $teams: the partners they named for the event's pair and team rounds (venue-parts.md §9; none = as without them).
 * $newPeopleLeft: how many people nobody has on the list its names may still bring in (OnlineVenueAttempts::roomForNewPeople()) -
 * beyond it a host decides, nobody is refused.
 * The door (venue.md §3 "As built: the door", VenueDoor): $doorKey = the venue's QR code key the browser brought,
 * $rememberedCheckInId / $rememberedSince = the remembered device's cookie (its signature checked by the caller), $host =
 * the signed-in player hosts the event (ONLINE_ROUNDS_MANAGE). The handler decides with them under the lock.
 * $clientIp: the visitor's address, for the join link's own limits when the door makes a new participant (anyone).
 * $deviceWaitToken: the secret of the check-in this browser already waits with (OnlineVenueCookie::readWait()) - one
 * browser waits for one answer at a time, and only it gets back the request of the same name (CheckInToVenueHandler).
 * Serialised with every other participant write of the event. The handler answers VenueCheckInOutcome.
 */
readonly final class CheckInToVenue implements SerializedByLock
{
    public const string MATCH_NEW = 'new';

    /**
     * @param list<VenueTeam> $teams
     * @param list<string> $askPartnersIn
     */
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
        public bool $repeatOnly = false,
        public array $teams = [],
        public int $newPeopleLeft = VenueTeamPlanner::MAX_NEW_PEOPLE,
        public null|string $doorKey = null,
        public bool $host = false,
        public null|string $rememberedCheckInId = null,
        public null|int $rememberedSince = null,
        public null|string $clientIp = null,
        public null|string $deviceWaitToken = null,
        // "Is this you?" (a signed-in player linked to nobody, VenueDoorSignedIn::PickOrJoin): the token of the name they
        // said they are (VenueAccountOffer), or MATCH_NEW for "None of these, I'm new"; null = not asked yet
        public null|string $match = null,
        // The pair and team rounds the page has not asked about yet ("Who is your partner?" comes after the name, and only
        // for the rounds this person plays in - VenuePartnersAsked); [] = asked already, or nothing to ask
        public array $askPartnersIn = [],
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
