<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Results\PartnersAtEvent;

/**
 * What a personal link opens (OnlineAccess::forToken()): the participant, their competition and the round their page is
 * about now - null while the competition has no round with online timing. `round` and `onlineRound` are null together;
 * `entry` is null when the participant is not entered in that round. `clock` is the round's clock as of `asOfMs`, the
 * moment the rows were read (taken before reading them, so a state never claims to be newer than what it holds).
 *
 * Pairs and teams (join-link.md §3.3, OnlineEntryHolder): `team` is the participant's pair/team in a pair/team round, and
 * `entry` is the row that holds the team's online entry - the captain's member row, whichever member's link this is. A
 * team without a captain yet (`awaitsCaptain`) shows the member's own row (nothing recorded on it) until the first phone's
 * contact claims the captaincy; a member row of a pair/team round in no team is not entered (`entry` null).
 */
final readonly class OnlineAccessContext
{
    public function __construct(
        public CompetitionParticipant $participant,
        public Competition $competition,
        public null|CompetitionRound $round,
        public null|OnlineRound $onlineRound,
        public null|CompetitionParticipantRound $entry,
        public null|RoundClock $clock,
        public int $asOfMs,
        public null|CompetitionTeam $team = null,
        public bool $awaitsCaptain = false,
        // The round ended while the participant was still puzzling and their end is not answered yet: it stays their
        // page's round although another one is next (OnlineAccess::roundWithOpenEnd())
        public bool $heldForEnd = false,
        // Every round of the competition with online timing, by start - the clocks that pick the page's round
        // (OnlineAccess), so the page follows them all (OfficialResultsSubscription::forOnlineParticipantOfEvent())
        /** @var list<string> */
        public array $onlineRoundIds = [],
        // One of them is for pairs or teams: only then the page asks whom the participant plays with (GetPartnersAtEvent, partners_panel.js)
        public bool $hasTeamRounds = false,
        // Those not begun: the page may move on to one of them by itself and then says when it is
        /** @var list<CompetitionRound> */
        public array $teamRoundsToCome = [],
        // They checked in and are not in this round (`entry` null) yet: a host still confirms their partner, or they have
        // nobody yet (venue-parts.md §9) - null for anybody else
        /** @var null|PartnersAtEvent::TO_CONFIRM|PartnersAtEvent::NOBODY */
        public null|string $awaits = null,
        // They solved the round in advance (venue-parts.md §7): no entry of the live round, the page says why
        public bool $solvedInAdvance = false,
        // The round ended before any host said who they play with (venue-parts.md §9): the page says that, not "not entered"
        public bool $notConfirmed = false,
        // The page stays with a round of theirs that is over (OnlineAccess::roundToStayOn()): what comes next for them, until
        // they go on or - at the latest - until this moment
        public null|CompetitionRound $nextRound = null,
        public null|int $staysUntilMs = null,
        // Another round of the event is over: their own result and time-lapse of it stay in reach (OnlineEarlierRounds)
        public bool $earlierRoundEnded = false,
    ) {
    }
}
