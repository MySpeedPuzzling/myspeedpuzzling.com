<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\OnlineCheckInRequest;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Entity\OnlineVenue;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\OnlineJoinRefused;
use SpeedPuzzling\Web\Exceptions\VenueCheckInRefused;
use SpeedPuzzling\Web\Exceptions\VenuePartnersAsked;
use SpeedPuzzling\Web\Message\CheckInToVenue;
use SpeedPuzzling\Web\Message\JoinOnlineRound;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Query\GetVenueEvents;
use SpeedPuzzling\Web\Query\GetVenueFormPlacements;
use SpeedPuzzling\Web\Query\GetVenueReplacement;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\VenueCheckInOutcome;
use SpeedPuzzling\Web\Results\VenueGuestTeams;
use SpeedPuzzling\Web\Services\CompetitionSelfJoin;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineJoinCoPuzzlers;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueAttempts;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueAccountMatches;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueCheckInRepeat;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoor;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueNameMatcher;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueTeamNames;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueTeamPlanner;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueTeamWriter;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\OnlineJoinWindow;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\VenueCheckInRefusal;
use SpeedPuzzling\Web\Value\VenueCheckInVia;
use SpeedPuzzling\Web\Value\VenueDoorCredentials;
use SpeedPuzzling\Web\Value\VenueDoorPolicy;
use SpeedPuzzling\Web\Value\VenueDoorWho;
use SpeedPuzzling\Web\Value\VenueTeam;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * A check-in at an organisation's online venue (docs/features/online-competitions/venue.md §3). Runs under the event's
 * participants lock and decides everything before the first write - a refusal (VenueCheckInRefused) leaves the event as
 * it was:
 * 1. the door (venue.md §3 "As built: the door"): the venue is open - whatever the event's door - and, where the door asks
 *    this person for the passcode (VenueDoor: recognised = a host, a proven place, a remembered device or account, the
 *    QR code's key), the passcode is its current one - one refusal for all of it (`door`); a wrong door key is no
 *    passcode, so it is refused the same. The event is one the venue checks people in to now (GetVenueEvents: the
 *    organisation's, public, online, in its window). A door for accounts only refuses every guest (`account_required`).
 *    The same form sent twice (a double tap) ends here with the outcome of its first request (VenueCheckInRepeat);
 * 2. "I'm playing instead of …" is always a request (`replaces` = the one participant the name matched, if one did) - at a
 *    door for the list only it must name somebody on the list, else `not_on_list` and nobody is asked;
 * 3. a signed-in player linked to a participant of the event who is going is in at once when that link is proven
 *    (CompetitionParticipant::isProvenToBeThePlayers()). A name they only picked from the list ("This is me") is nobody's
 *    proof and never hands out the personal link, and neither does a participant whose last check-in a host took back
 *    or who gave every round to a substitute: all are a host's decision. One with a request waiting gets it again;
 *    3b. a signed-in player linked to nobody of the event, at a door whose signed-in people pick or join
 *    (VenueDoorSignedIn::PickOrJoin) and an event that does not manage registration: "Is this you?" among the free names
 *    that match their profile name, else a new participant by the join link's rules (pickOrJoin()); a door that waits
 *    (VenueDoorSignedIn::Wait) goes on as below;
 * 4. a name (the guest's, or the profile name of a signed-in player linked to nobody there) is compared with the event's
 *    people (VenueNameMatcher). **Exactly one free exact match** (not linked to an account, not used, going) is in at
 *    once - and only for a guest. Anything else that matches - linked, used, several, or only similar - is a request:
 *    the passcode is known to every buyer of a puzzle, so a name alone never opens an account holder's entry;
 * 5. no match at all - by the door's "Who can take part" (VenueDoorWho): only the list = refused with a neutral line
 *    (`not_on_list`), nobody is asked; the list and whom a host lets in = a request; anyone with the address = a new
 *    participant through the join link's own handler (JoinOnlineRoundHandler, called in this transaction - its every
 *    check runs before its first write) while the event's join link is on, a solo round takes people by it
 *    (OnlineJoinWindow) and the event does not manage registration; otherwise a request. Partners' names make people
 *    nobody had on the list only at such an open door that takes guests ($newPeopleLeft 0 otherwise: a host confirms).
 * 6. the partners named for pair and team rounds (venue-parts.md §9, VenueTeamPlanner): worked out for every round before
 *    the first write; the clear pairs/teams are made with the check-in (VenueTeamWriter). **A partner's unclear name never
 *    keeps the person at the door**: whoever has a place here (on the list, or a round that takes them alone) is in at
 *    once, and a host answers for that round later (`partnersToConfirm`, ConfirmVenuePartners). Only an event whose rounds
 *    open by link are for pairs and teams takes a new person together with a partner - without a clear one they wait.
 *    The page asks about the partners only after this decision (askPartnersFirst(), VenuePartnersAsked): whoever is in
 *    by their own place only for the pair/team rounds they play in without a full pair or team, everybody else for all.
 * In = a personal link (given when missing), `checkedInAt` set (after any join - register() empties it) and the record
 * `admitted`. A request = the record `pending` with the waiting browser's secret. A guest's name waits once at the event
 * (the same browser gets its request back, another one `name_waiting` - after NAME_HELD_FOR_SECONDS it takes the old
 * one's place), a browser asking for another name withdraws its earlier request (a guard: the page sends a waiting browser
 * to its waiting page first), and the guests' queue holds at most max(MIN_PENDING_CAP, 2 × the people going) - beyond,
 * or past the address's `online_venue_requests` limit, `too_many`. Signed-in players' requests are outside that queue.
 */
#[AsMessageHandler]
readonly final class CheckInToVenueHandler
{
    /** The fewest waiting guest check-ins an event's queue holds - a real evening of 150 people stays far below its 300 */
    public const int MIN_PENDING_CAP = 50;

    /** How long a guest's waiting request holds its name against another browser's - after that a new one takes its place */
    public const int NAME_HELD_FOR_SECONDS = 600;

    public function __construct(
        private OnlineVenueRepository $venueRepository,
        private CompetitionRepository $competitionRepository,
        private CompetitionParticipantRepository $participantRepository,
        private OnlineCheckInRequestRepository $requestRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private PlayerRepository $playerRepository,
        private GetVenueEvents $getVenueEvents,
        private GetCompetitionParticipants $getCompetitionParticipants,
        private GetVenueReplacement $getVenueReplacement,
        private VenueNameMatcher $nameMatcher,
        private VenueCheckInRepeat $repeat,
        private JoinOnlineRoundHandler $joinOnlineRoundHandler,
        private OnlineJoinCoPuzzlers $coPuzzlers,
        private VenueTeamPlanner $teamPlanner,
        private VenueTeamWriter $teamWriter,
        private CompetitionSelfJoin $competitionSelfJoin,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private GetVenueFormPlacements $getVenueFormPlacements,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private VenueDoor $door,
        private VenueAccountMatches $accountMatches,
        private ParticipantLinks $participantLinks,
        private RateLimiterFactoryInterface $onlineJoinIpLimiter,
        private RateLimiterFactoryInterface $onlineJoinEventLimiter,
        private RateLimiterFactoryInterface $onlineVenueRequestsLimiter,
        private RoundRegistrations $roundRegistrations,
    ) {
    }

    /**
     * @throws VenueCheckInRefused
     */
    public function __invoke(CheckInToVenue $message): VenueCheckInOutcome
    {
        $now = $this->clock->now();
        $venue = $this->venueRepository->get($message->venueId);
        // As it is now: the page loaded it before the lock, the passcode may have changed or the venue closed since
        $this->venueRepository->refresh($venue);

        // 1. The door - an open venue, whatever the event's door, then the passcode wherever it asks one; one answer for both
        if ($venue->isOpen === false) {
            throw new VenueCheckInRefused(VenueCheckInRefusal::Door);
        }

        $competition = $this->competitionRepository->get($message->competitionId);
        // Its own door as it is now, and every row the door reads (fresh) - the page asked the door before the lock
        $this->competitionRepository->refresh($competition);
        $policy = $venue->doorOf($competition);
        $credentials = new VenueDoorCredentials($message->passcode, $message->doorKey, $message->playerId, $message->host, $message->rememberedCheckInId, $message->rememberedSince);
        $door = $this->door->assess($venue, $policy, $competition->id->toString(), $credentials, $now, fresh: true);

        if ($this->door->opens($venue, $door, $credentials) === false) {
            throw new VenueCheckInRefused(VenueCheckInRefusal::Door);
        }

        if ($this->getVenueEvents->openOne($venue->organization->id->toString(), $message->competitionId, $now) === null) {
            throw new VenueCheckInRefused(VenueCheckInRefusal::NotNow);
        }

        // An account only: every guest path is closed
        if ($message->playerId === null && $policy->takesGuests() === false) {
            throw new VenueCheckInRefused(VenueCheckInRefusal::AccountRequired);
        }

        $via = VenueCheckInVia::of($policy, $door->proof);
        // People nobody had on the list come from partners' names only through an open door
        $newPeopleLeft = $policy->who === VenueDoorWho::Anyone && $policy->takesGuests() ? $message->newPeopleLeft : 0;
        $player = $message->playerId !== null ? $this->playerRepository->get($message->playerId) : null;
        $typedName = $player !== null ? PlayerDisplayName::of($player->name, $player->code) : self::checkedName($message->typedName);
        $insteadOf = VenueCheckInRepeat::normalized($message->insteadOfName);

        if (mb_strlen($insteadOf) > OnlineCheckInRequest::NAME_MAX_LENGTH) {
            throw new VenueCheckInRefused(VenueCheckInRefusal::NameTooLong);
        }

        $picked = array_any($message->teams, static fn (VenueTeam $team): bool => array_any($team->members, static fn (OnlineJoinMember $member): bool => $member->pickedPlayerId !== null));
        $teams = VenueTeamNames::checked($message->teams, $typedName, $player !== null && $picked ? $this->coPuzzlers->offeredTo($player->id->toString()) : []);

        // The same form a second time (a double tap): what the first request came to, never a second check-in
        $repeated = $this->repeat->outcomeOf($message->waitToken, $message->venueId, $competition->id->toString(), $message->playerId, $typedName, $insteadOf, $now, $teams);

        if ($repeated !== null) {
            return $repeated;
        }

        if ($message->repeatOnly) {
            throw new VenueCheckInRefused(VenueCheckInRefusal::Expired);
        }

        // A form sent again for another name, or long after (Back): a check-in of its own
        $formSecret = $this->requestRepository->findByWaitToken($message->waitToken) === null ? $message->waitToken : OnlineToken::generate();

        // A player asking again while their request waits - the same request, never a second one
        if ($player !== null) {
            $waiting = $this->requestRepository->findPendingOfPlayer($competition->id->toString(), $player->id->toString());

            if ($waiting !== null && $waiting->waitToken !== null) {
                return new VenueCheckInOutcome($waiting->id->toString(), waitToken: $waiting->waitToken);
            }
        }

        // 2. Playing instead of somebody - always the host's decision; at a door for the list only, instead of somebody on it
        // (a name matching nobody there would be anybody's way to ask the hosts)
        if ($insteadOf !== '') {
            $insteadOfMatches = $this->nameMatcher->match($competition->id->toString(), $insteadOf);

            if ($policy->who === VenueDoorWho::ListOnly && $insteadOfMatches->isEmpty()) {
                throw new VenueCheckInRefused(VenueCheckInRefusal::NotOnList);
            }

            $replaced = $insteadOfMatches->single();
            $this->askPartnersFirst($message, null);

            return $this->request($message, $via, $formSecret, $venue, $competition, $player, $typedName, $teams, null, $now, $insteadOf, $replaced?->participantId);
        }

        // 3. A signed-in player on the list
        if ($player !== null) {
            $connections = $this->getCompetitionParticipants->getPlayerConnections($competition->id->toString(), $player->id->toString());

            if ($connections !== []) {
                $participant = $this->participantRepository->get($connections[0]);
                $this->participantRepository->refresh($participant);

                // The link must say more than "they picked this name" (anybody may, with the open claim policy), and a host
                // who took this participant's check-in back decides again - as for one whose every round went to
                // somebody else: their place leads nowhere
                if (
                    $participant->isGoing() === false
                    || $participant->isProvenToBeThePlayers() === false
                    || $this->requestRepository->wasLastTakenBack($participant->id->toString())
                    || $this->getVenueReplacement->isReplaced($participant->id->toString())
                ) {
                    $this->askPartnersFirst($message, null);

                    return $this->request($message, $via, $formSecret, $venue, $competition, $player, $typedName, $teams, $participant->id->toString(), $now);
                }

                $this->askPartnersFirst($message, $participant);
                $theirTeams = $this->teamPlanner->forGuest($competition, $participant, $typedName, $player, $teams, $now, $newPeopleLeft);

                // Their account is the proof they hold this row's link (CompetitionSelfJoin::handOwnLink()'s rule)
                $participant->confirmOnlineLink($now);
                $this->giveTheRoundsOfANewPerson($participant, null, $now);

                return $this->admit($message, $via, $formSecret, $venue, $competition, $player, $typedName, $teams, $theirTeams, $participant, $now, created: false);
            }
        }

        // 3b. Signed in and linked to nobody here, at a door whose signed-in people pick their name or join (Jan,
        // 2026-12-22) - never at an event that manages registration (a paid one): a host decides there, as before
        if ($player !== null && $policy->signedInPickOrJoin() && $competition->registrationManaged === false) {
            $picked = $this->pickOrJoin($message, $via, $formSecret, $venue, $competition, $policy, $player, $typedName, $teams, $now, $newPeopleLeft);

            if ($picked !== null) {
                return $picked;
            }
        }

        // 4. The name
        $matches = $this->nameMatcher->match($competition->id->toString(), $player !== null ? ($player->name ?? '') : $typedName);

        // Without any secret - a door that asks nobody the passcode and recognised nothing - a typed name proves nothing at
        // all: a place on the list is a host's decision then; a new name still joins at once (step 5)
        $nothingProven = $door->asksPasscode === false && $door->isRecognised() === false;

        if ($player === null && $nothingProven === false) {
            $free = $matches->theOneFree();

            if ($free !== null) {
                $participant = $this->participantRepository->get($free->participantId);
                $this->participantRepository->refresh($participant);

                // Read again under the lock: somebody else may have taken it since the matcher looked
                if ($participant->player === null && $participant->checkedInAt === null && $participant->isGoing()) {
                    $this->askPartnersFirst($message, $participant);
                    $theirTeams = $this->teamPlanner->forGuest($competition, $participant, $typedName, null, $teams, $now, $newPeopleLeft);
                    $this->giveTheRoundsOfANewPerson($participant, $typedName, $now);

                    return $this->admit($message, $via, $formSecret, $venue, $competition, null, $typedName, $teams, $theirTeams, $participant, $now, created: false);
                }
            }
        }

        if ($matches->isEmpty() === false) {
            $this->askPartnersFirst($message, null);

            return $this->request($message, $via, $formSecret, $venue, $competition, $player, $typedName, $teams, $matches->single()?->participantId, $now);
        }

        // 5. Nobody of that name: the door decides - turned away (only the list), the host's (the list and whom they let in),
        // or a new participant while the round takes people by link (anyone with the address)
        if ($policy->who === VenueDoorWho::ListOnly) {
            throw new VenueCheckInRefused(VenueCheckInRefusal::NotOnList);
        }

        if ($policy->who === VenueDoorWho::ListAndAsked) {
            $this->askPartnersFirst($message, null);

            return $this->request($message, $via, $formSecret, $venue, $competition, $player, $typedName, $teams, null, $now);
        }

        $this->askPartnersFirst($message, null);
        $theirTeams = $this->teamPlanner->forGuest($competition, null, $typedName, $player, $teams, $now, $newPeopleLeft);
        $joined = $this->joinAsNew($competition, $player, $typedName, $message->locale, withPartner: $theirTeams->plans !== [], clientIp: $message->clientIp);

        if ($joined === null) {
            return $this->request($message, $via, $formSecret, $venue, $competition, $player, $typedName, $teams, null, $now);
        }

        return $this->admit($message, $via, $formSecret, $venue, $competition, $player, $typedName, $teams, $theirTeams, $joined, $now, created: true);
    }

    /**
     * "Signed-in people not on my list" = pick or join (VenueDoorSignedIn::PickOrJoin, venue.md §3 "As built: signed-in
     * people not on the list"), for an account linked to nobody of the event:
     * - free names of the list that match their profile name (VenueAccountMatches): "Is this you?" first (WhichOneIsYou,
     *   nothing written); "Yes, I'm …" links the account to that name (ParticipantLinkMethod::VenueMatch, the record's
     *   `linkedAccount` - a take-back unlinks it) and they are in - only while the name is still free now, under the lock:
     *   taken meanwhile (another account was quicker) = a request with that candidate;
     * - "None of these, I'm new", or no name like theirs: a new participant at once by the join link's rules (joinAsNew()),
     *   else a request - and at a door for the list only nobody new: back to the steps below;
     * - their name only matches a place that is not free (another account's, used, asked for): back to the steps below,
     *   where a host decides.
     * Null = the steps below decide.
     *
     * @param list<VenueTeam> $teams
     *
     * @throws VenueCheckInRefused
     */
    private function pickOrJoin(
        CheckInToVenue $message,
        VenueCheckInVia $via,
        string $formSecret,
        OnlineVenue $venue,
        Competition $competition,
        VenueDoorPolicy $policy,
        Player $player,
        string $typedName,
        array $teams,
        DateTimeImmutable $now,
        int $newPeopleLeft,
    ): null|VenueCheckInOutcome {
        // A host took a check-in of theirs back here: never their own way in again, a host decides (as in step 3)
        if ($this->requestRepository->wasTakenBackFromPlayer($competition->id->toString(), $player->id->toString())) {
            return null;
        }

        $offer = $this->accountMatches->of($competition->id->toString(), $player->id->toString(), $player->name);

        if ($offer->claimsEnded || $offer->onlyTaken()) {
            return null;
        }

        if ($message->match === null && $offer->offered !== []) {
            throw new VenueCheckInRefused(VenueCheckInRefusal::WhichOneIsYou);
        }

        if ($message->match !== null && $message->match !== CheckInToVenue::MATCH_NEW) {
            $chosen = $offer->offers($message->match);

            if ($chosen === null) {
                $this->askPartnersFirst($message, null);

                return $this->request($message, $via, $formSecret, $venue, $competition, $player, $typedName, $teams, $offer->matched($message->match), $now);
            }

            $participant = $this->participantRepository->get($chosen->participantId);
            $this->participantRepository->refresh($participant);

            // Read again under the lock: somebody else may have taken it since the question - and a place whose check-in a
            // host took back is a host's decision again
            if (
                $participant->player !== null
                || $participant->checkedInAt !== null
                || $participant->isGoing() === false
                || $this->requestRepository->wasLastTakenBack($participant->id->toString())
                || $this->getVenueReplacement->isReplaced($participant->id->toString())
            ) {
                $this->askPartnersFirst($message, null);

                return $this->request($message, $via, $formSecret, $venue, $competition, $player, $typedName, $teams, $participant->id->toString(), $now);
            }

            $this->askPartnersFirst($message, $participant);
            $theirTeams = $this->teamPlanner->forGuest($competition, $participant, $typedName, $player, $teams, $now, $newPeopleLeft);
            $this->participantLinks->link($participant, $player, ParticipantLinkMethod::VenueMatch, $player, $now);
            // Their account holds this row's link from now on: the next check-in knows them (step 3)
            $participant->confirmOnlineLink($now);
            $this->giveTheRoundsOfANewPerson($participant, null, $now);

            return $this->admit($message, $via, $formSecret, $venue, $competition, $player, $typedName, $teams, $theirTeams, $participant, $now, created: false, linkedAccount: true);
        }

        // A free place matched them too loosely for one tap (or too many did): "None of these" is no way past it
        if ($policy->who === VenueDoorWho::ListOnly || $offer->hostDecides) {
            return null;
        }

        $this->askPartnersFirst($message, null);
        $theirTeams = $this->teamPlanner->forGuest($competition, null, $typedName, $player, $teams, $now, $newPeopleLeft);
        $joined = $this->joinAsNew($competition, $player, $typedName, $message->locale, withPartner: $theirTeams->plans !== [], clientIp: $message->clientIp);

        if ($joined === null) {
            return $this->request($message, $via, $formSecret, $venue, $competition, $player, $typedName, $teams, null, $now);
        }

        return $this->admit($message, $via, $formSecret, $venue, $competition, $player, $typedName, $teams, $theirTeams, $joined, $now, created: true);
    }

    /**
     * "Who is your partner?" before anything is written (venue.md "As built: A1", "The partner step asks only who plays
     * in a pair"): the page sends the rounds it has not asked about yet. Somebody the door lets in at once by their place
     * ($own) is asked only for the pair and team rounds they play in without a full pair or team
     * (VenueTeamPlanner::roundsToAsk()) - a Solo-only person goes straight in. Everybody else - a new name, a request for
     * a host, "instead of" - is asked for every one of them, as before: the door must not tell them apart by the question.
     *
     * @throws VenuePartnersAsked
     */
    private function askPartnersFirst(CheckInToVenue $message, null|CompetitionParticipant $own): void
    {
        if ($message->askPartnersIn === []) {
            return;
        }

        $asked = $own === null ? array_values(array_map(strtolower(...), $message->askPartnersIn)) : $this->teamPlanner->roundsToAsk($own, $message->askPartnersIn);

        if ($asked !== []) {
            throw new VenuePartnersAsked($asked);
        }
    }

    /**
     * The join link's own handler, in this transaction - null when the event takes nobody by link now (the join link is
     * off, no solo round's joining is open, the event manages registration) or the join refused. With no solo round to join
     * somebody who comes with a partner is a new person of their pair/team round ($withPartner: the plan found it open).
     */
    private function joinAsNew(Competition $competition, null|Player $player, string $typedName, string $locale, bool $withPartner, null|string $clientIp): null|CompetitionParticipant
    {
        if ($competition->onlineJoinToken === null || $competition->registrationManaged) {
            return null;
        }

        $soloRound = $this->openSoloRound($competition, $this->clock->now());

        if ($soloRound === null && $withPartner === false) {
            return null;
        }

        // A new participant by the door counts in the join link's own limits (OnlineJoinController shares the buckets):
        // the venue's address is no way around them. The address anonymised as every venue limit takes it (an IPv6 client
        // by its /64, OnlineVenueAttempts::addressOf()), so a client cannot rotate inside its own network
        foreach ([$this->onlineJoinIpLimiter->create(OnlineVenueAttempts::addressOf($clientIp)), $this->onlineJoinEventLimiter->create($competition->id->toString())] as $limiter) {
            if ($limiter->consume()->isAccepted() === false) {
                throw new VenueCheckInRefused(VenueCheckInRefusal::TooMany);
            }
        }

        if ($soloRound === null) {
            return $this->newPerson($competition, $player, $typedName);
        }

        try {
            // Every check of the join runs before its first write: a refusal leaves nothing behind
            $outcome = ($this->joinOnlineRoundHandler)(new JoinOnlineRound(
                competitionId: $competition->id->toString(),
                roundId: $soloRound->round->id->toString(),
                joinToken: $competition->onlineJoinToken,
                playerId: $player?->id->toString(),
                joinerName: $player === null ? $typedName : null,
                country: null,
                members: [],
                teamName: null,
                email: null,
                knownParticipantToken: null,
                locale: $locale,
            ));
        } catch (OnlineJoinRefused) {
            return null;
        }

        if ($outcome->waitlisted) {
            return null;
        }

        return $this->participantRepository->get($outcome->participantId);
    }

    /**
     * The round a new person joins by the event's link
     */
    private function openSoloRound(Competition $competition, DateTimeImmutable $now): null|OnlineRound
    {
        return array_find(
            $this->onlineRoundRepository->ofCompetition($competition->id->toString()),
            static fn (OnlineRound $onlineRound): bool => $onlineRound->round->category === RoundCategory::Solo && OnlineJoinWindow::isOpen($onlineRound, $now),
        );
    }

    /**
     * Nobody had them on the list, a partner's form made them - and now they come themselves: the individual round a new
     * person gets and the name as they write it, so who of the two pressed first does not matter. Never for somebody the
     * organiser has on the list.
     */
    private function giveTheRoundsOfANewPerson(CompetitionParticipant $participant, null|string $typedName, DateTimeImmutable $now): void
    {
        $competition = $participant->competition;

        if (
            $participant->checkedInAt !== null
            || $this->getVenueFormPlacements->ofParticipant($competition->id->toString(), $participant->id->toString())->isMadeByAForm($participant->id->toString()) === false
        ) {
            return;
        }

        if ($typedName !== null) {
            $participant->updateName($typedName);
        }

        $soloRound = $competition->onlineJoinToken === null || $competition->registrationManaged ? null : $this->openSoloRound($competition, $now);

        if ($soloRound !== null && $this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $soloRound->round->id->toString()) === null) {
            $entry = new CompetitionParticipantRound(Uuid::uuid7(), $participant, $soloRound->round);
            $this->participantRoundRepository->save($entry);
            $this->roundRegistrations->entriesMade($entry);
        }

        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($competition->id->toString(), boardToo: true), [new DispatchAfterCurrentBusStamp()]);
    }

    private function newPerson(Competition $competition, null|Player $player, string $typedName): CompetitionParticipant
    {
        if ($player !== null) {
            return $this->competitionSelfJoin->takeOwnRow($competition, $player, ParticipantLinkMethod::JoinLink);
        }

        $participant = new CompetitionParticipant(
            id: Uuid::uuid7(),
            name: $typedName,
            country: null,
            competition: $competition,
            source: ParticipantSource::JoinLink,
        );
        $this->participantRepository->save($participant);

        return $participant;
    }

    /**
     * @param list<VenueTeam> $teams
     */
    private function admit(
        CheckInToVenue $message,
        VenueCheckInVia $via,
        string $formSecret,
        OnlineVenue $venue,
        Competition $competition,
        null|Player $player,
        string $typedName,
        array $teams,
        VenueGuestTeams $theirTeams,
        CompetitionParticipant $participant,
        DateTimeImmutable $now,
        bool $created,
        bool $linkedAccount = false,
    ): VenueCheckInOutcome {
        if ($participant->onlineToken === null) {
            $participant->assignOnlineToken(OnlineToken::generate(), $now);
        }

        // After any join (register() empties it) - the first arrival stays
        if ($participant->checkedInAt === null) {
            $participant->checkIn($now);
        }

        $record = new OnlineCheckInRequest(
            id: Uuid::fromString($message->checkInId),
            venue: $venue,
            competition: $competition,
            typedName: $typedName,
            player: $player,
            participant: $participant,
            createdAt: $now,
            waitToken: $formSecret,
            teams: $teams,
            via: $via,
        );
        $record->admit($participant, $now, $created, $linkedAccount);

        // Checked in once more (a player's second tap, with a partner this time): the last word about a round counts
        foreach ($teams === [] ? [] : $this->requestRepository->inOfParticipant($participant->id->toString()) as $earlier) {
            $earlier->answeredAgain(array_map(static fn (VenueTeam $team): string => $team->roundId, $teams));
        }

        $made = $this->teamWriter->write($theirTeams->plans, $participant, $player, byHost: false, typedAt: $now);
        $record->broughtAlong($made->cameWith);
        $record->leavePartnersToConfirm([...$theirTeams->toConfirm, ...$made->notMade]);
        $this->requestRepository->save($record);

        return new VenueCheckInOutcome(
            checkInId: $message->checkInId,
            participantId: $participant->id->toString(),
            onlineToken: $participant->onlineToken,
            guestRow: $participant->player === null,
            changedTokens: $made->changedTokens,
            newPartners: $made->newPeople(),
        );
    }

    /**
     * @param list<VenueTeam> $teams
     */
    private function request(
        CheckInToVenue $message,
        VenueCheckInVia $via,
        string $formSecret,
        OnlineVenue $venue,
        Competition $competition,
        null|Player $player,
        string $typedName,
        array $teams,
        null|string $candidateId,
        DateTimeImmutable $now,
        null|string $insteadOf = null,
        null|string $replacedId = null,
    ): VenueCheckInOutcome {
        $competitionId = $competition->id->toString();
        /** @var array<string, OnlineCheckInRequest> $going the guest requests this one takes the place of, by id */
        $going = [];

        // A guest: one name waits once at the event, and one browser waits for one answer (its cookie holds one secret).
        // Without it an open door - where a typed name of the list is a host's decision - would let anybody fill the
        // hosts' queue with every name, and a host saying yes to many at once could let the wrong person in.
        // A signed-in player's request is none of this: their account is who they are (findPendingOfPlayer() gives them
        // theirs back), and the guests' queue never keeps them out.
        if ($player === null) {
            $device = $message->deviceWaitToken !== null ? $this->requestRepository->findByWaitToken($message->deviceWaitToken) : null;
            $guests = $this->requestRepository->pendingGuestsOf($competitionId);

            foreach ($guests as $waiting) {
                if (VenueNameMatcher::areSame($waiting->typedName, $typedName) === false) {
                    continue;
                }

                // This browser's own request of that name (its wait cookie, or the very form it was sent with): the same one
                // again, no second row
                $ownBrowser = ($device !== null && $waiting->id->equals($device->id)) || $waiting->waitToken === $message->waitToken;

                if ($ownBrowser && $waiting->waitToken !== null) {
                    return new VenueCheckInOutcome($waiting->id->toString(), waitToken: $waiting->waitToken);
                }

                // Somebody else's, waiting a while: no host took it up, so a name of the list is never held by whoever
                // typed it first - this request takes its place (that browser's waiting page goes back to the form)
                if ($now->getTimestamp() - $waiting->createdAt->getTimestamp() >= self::NAME_HELD_FOR_SECONDS) {
                    $going[$waiting->id->toString()] = $waiting;

                    continue;
                }

                // Somebody else's, just asked: never their secret - it would follow the host's yes to that person's link
                throw new VenueCheckInRefused(VenueCheckInRefusal::NameWaiting);
            }

            // A guard of the handler: the web page never asks it - a browser that waits is sent to its waiting page first
            // (303), where "Start over" withdraws its request before another name is typed. A direct caller of the message
            // with a waiting browser's secret and another name still leaves one request per browser.
            if ($device !== null && $device->isPending() && $device->player === null && $device->competition->id->equals($competition->id)) {
                $going[$device->id->toString()] = $device;
            }

            // The guests' queue's ceiling - room for a whole evening's list twice over, never fewer than MIN_PENDING_CAP.
            // Checked before anything changes: a refusal leaves every request as it was
            $cap = max(self::MIN_PENDING_CAP, 2 * $this->participantRepository->countGoing($competitionId));

            if (count($guests) - count($going) >= $cap) {
                throw new VenueCheckInRefused(VenueCheckInRefusal::TooMany);
            }

            // ...and no address fills it: a few new guest requests per address (of IPv6 its /64) and window
            if ($this->onlineVenueRequestsLimiter->create(OnlineVenueAttempts::addressOf($message->clientIp))->consume()->isAccepted() === false) {
                throw new VenueCheckInRefused(VenueCheckInRefusal::TooMany);
            }
        }

        // Another name from a browser that already waits, an old request of this name from another one: this one now
        foreach ($going as $earlier) {
            $earlier->withdraw($now);
        }

        $this->requestRepository->save(new OnlineCheckInRequest(
            id: Uuid::fromString($message->checkInId),
            venue: $venue,
            competition: $competition,
            typedName: $typedName,
            player: $player,
            participant: $candidateId !== null ? $this->participantRepository->get($candidateId) : null,
            createdAt: $now,
            waitToken: $formSecret,
            insteadOfName: $insteadOf,
            replaces: $replacedId !== null ? $this->participantRepository->get($replacedId) : null,
            teams: $teams,
            via: $via,
        ));

        return new VenueCheckInOutcome($message->checkInId, waitToken: $formSecret);
    }

    /**
     * @throws VenueCheckInRefused
     */
    private static function checkedName(null|string $name): string
    {
        $name = VenueCheckInRepeat::normalized($name);

        if ($name === '') {
            throw new VenueCheckInRefused(VenueCheckInRefusal::NameMissing);
        }

        if (mb_strlen($name) > OnlineCheckInRequest::NAME_MAX_LENGTH) {
            throw new VenueCheckInRefused(VenueCheckInRefusal::NameTooLong);
        }

        return $name;
    }
}
