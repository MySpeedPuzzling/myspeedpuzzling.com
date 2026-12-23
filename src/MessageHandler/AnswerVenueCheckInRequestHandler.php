<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\OnlineCheckInRequest;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineCheckInRequestNotFound;
use SpeedPuzzling\Web\Exceptions\VenueAnswerRefused;
use SpeedPuzzling\Web\Message\AnswerVenueCheckInRequest;
use SpeedPuzzling\Web\Query\GetVenueFormPlacements;
use SpeedPuzzling\Web\Query\GetVenueReplacement;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\VenueCheckInAnswer;
use SpeedPuzzling\Web\Results\VenueTeamPlan;
use SpeedPuzzling\Web\Results\VenueTeamsMade;
use SpeedPuzzling\Web\Services\CompetitionSelfJoin;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueCheckInRepeat;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueNameMatcher;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueSubstitution;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueTeamPlanner;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueTeamWriter;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\VenueAnswerRefusal;
use SpeedPuzzling\Web\Value\VenueTeam;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host's answer to a check-in waiting at the online venue (docs/features/online-competitions/venue.md §3). Under the
 * event's participants lock, every check before the first write:
 * - **No**: the request is declined - the waiting page says the organiser could not let them in this way (never why).
 *   A participant it named needs a host the next time too (GetVenueNameCandidates counts a declined check-in as used).
 * - **Yes, as a participant** of the event: a guest is never let in as a participant linked to an account (the join
 *   link's rule - results go to profiles), a signed-in player never as somebody else's; a player let in as a row linked
 *   to nobody is linked to it (ParticipantLinks, the host vouches = `organiser`; the record remembers it - a take-back
 *   unlinks again). A waitlisted participant leaves the
 *   waitlist (the host let them in). Who gave every round to a substitute before is entered again as a new person is.
 * - **Yes, as a new person**: a new row (a guest: source `manual` - the host added them; a player: their own row,
 *   CompetitionSelfJoin) entered in every solo round with online timing whose clock has not ended. Two people of one name
 *   must stay apart from the first day (venue-parts.md §8, §9): when somebody at the event has the name already, the yes
 *   is refused until the host adds what tells them apart (`shownName` - a surname, a city), and the new participant gets
 *   that name. A substitute who becomes a new participant the same.
 * - **Yes to "I'm playing instead of …"**: the substitute takes over the rounds the host ticked (`roundIds`) - those that
 *   may still go (VenueSubstitution::remainingEntries(), worked out again here: the clock not started, no online entry, no
 *   official data), each entry with its team, captaincy, division and table. The substitute is a **new** participant, or
 *   the one the player already provably is - then their own rounds and link stay. The original keeps their row, account
 *   link and the other rounds, and their personal link while a round is left; with none left they get a new one and the
 *   old stops. Nothing to hand over = refused; the host may still let them in as a new person ($asNewPerson - also when
 *   the name they replace matched nobody).
 * - **The partners they named** (venue-parts.md §9) come in with any of these yeses, unless the host lets in this person
 *   alone: who each one is the host says (VenueTeamPlanner::byHost(), before the first write), the pairs/teams are made with
 *   the yes (VenueTeamWriter). Nobody is taken out of another pair/team - but what they say
 *   themselves stands above the form that put them into theirs (venue-parts.md §9); one that runs may still get theirs, one that is over stays as it is.
 * A yes hands over the personal link (given when missing), sets `checkedInAt` and records who decided. Returns the
 * links it replaced: the caller forgets their cached heartbeat lookups once committed.
 */
#[AsMessageHandler]
readonly final class AnswerVenueCheckInRequestHandler
{
    public function __construct(
        private OnlineCheckInRequestRepository $requestRepository,
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private PlayerRepository $playerRepository,
        private CompetitionSelfJoin $competitionSelfJoin,
        private ParticipantLinks $participantLinks,
        private VenueSubstitution $venueSubstitution,
        private VenueNameMatcher $nameMatcher,
        private GetVenueReplacement $getVenueReplacement,
        private VenueTeamPlanner $teamPlanner,
        private VenueTeamWriter $teamWriter,
        private GetVenueFormPlacements $getVenueFormPlacements,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private RoundRegistrations $roundRegistrations,
    ) {
    }

    /**
     * @throws OnlineCheckInRequestNotFound
     * @throws CompetitionParticipantNotFound
     * @throws VenueAnswerRefused
     */
    public function __invoke(AnswerVenueCheckInRequest $message): VenueCheckInAnswer
    {
        $now = $this->clock->now();
        $request = $this->requestRepository->getOfCompetition($message->competitionId, $message->requestId);

        if ($request->isPending() === false) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::NotPending);
        }

        $host = $this->playerRepository->get($message->actingPlayerId);

        if ($message->accept === false) {
            $request->decline($host, $now);

            return new VenueCheckInAnswer(null, $request->typedName);
        }

        // A door for accounts only has no guests - a guest's request from before the switch is a no or nothing
        if ($request->player === null && $request->venue->doorOf($request->competition)->takesGuests() === false) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::AccountRequired);
        }

        // A yes: a new person, a name linked to an account or rounds handed over - the event's open pages read again who
        // is who and their live boards (after the commit; a refusal below rolls it back with everything else)
        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($request->competition->id->toString(), boardToo: true), [new DispatchAfterCurrentBusStamp()]);

        if ($request->isSubstitution() && $message->asNewPerson === false) {
            return $this->substitute($request, $message, $message->participantId ?? $request->replaces?->id->toString(), $host, $now);
        }

        if ($message->asNewPerson || $message->participantId === null) {
            $own = $this->rowToKeep($request);
            $name = $own === null ? $this->nameOfNewPerson($request, $message->shownName) : $own->name;
            $teams = $this->teams($request, $message, $own, $name, $now);
            $participant = $own ?? $this->newPerson($request, $name);
            $this->confirm($request, $participant, $now);
            $this->enterOpenSoloRounds($request->competition, $participant, $now);
            $made = $this->letIn($request, $participant, $host, $now, $teams, created: $own === null);

            return new VenueCheckInAnswer($participant->id->toString(), $participant->name, changedTokens: $made->changedTokens, partners: $this->partners($participant, $made, $teams['plans'], $now), endedRounds: $teams['unchanged'], leftAlone: $made->leftAlone);
        }

        $participant = $this->participantRepository->getActiveOfCompetition($message->competitionId, $message->participantId);
        $this->participantRepository->refresh($participant);
        $player = $request->player;

        if ($player === null && $participant->player !== null) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::LinkedToAccount);
        }

        if ($player !== null && $participant->player !== null && $participant->isConnectedTo($player) === false) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::LinkedToAccount);
        }

        $teams = $this->teams($request, $message, $participant, $participant->name, $now);
        // Nobody had them on the list, a partner named them: the rounds of a new person, and their own spelling of the name
        $isMadeByAForm = $participant->checkedInAt === null && $this->getVenueFormPlacements->ofParticipant($request->competition->id->toString(), $participant->id->toString())->isMadeByAForm($participant->id->toString());

        if ($isMadeByAForm && VenueNameMatcher::areSame($participant->name, $request->typedName)) {
            $participant->updateName($request->typedName);
        }

        $linkedAccount = false;

        if ($player !== null && $participant->player === null) {
            $this->competitionSelfJoin->releaseOtherParticipants($request->competition->id->toString(), $player, keep: $participant, keepRowsInUse: true);
            $this->participantLinks->link($participant, $player, ParticipantLinkMethod::Organiser, $host, $now);
            $linkedAccount = true;
        }

        $this->confirm($request, $participant, $now);

        // They gave every round away and the host lets them play after all, or a partner's form made them and they come now: in
        // again, like a new person
        if ($this->getVenueReplacement->isReplaced($participant->id->toString()) || $isMadeByAForm) {
            $this->enterOpenSoloRounds($request->competition, $participant, $now);
        }

        $made = $this->letIn($request, $participant, $host, $now, $teams, created: false, linkedAccount: $linkedAccount);

        return new VenueCheckInAnswer($participant->id->toString(), $participant->name, changedTokens: $made->changedTokens, partners: $this->partners($participant, $made, $teams['plans'], $now), endedRounds: $teams['unchanged'], leftAlone: $made->leftAlone);
    }

    /**
     * What becomes of the partners the request names - worked out before anything is written
     *
     * @param null|CompetitionParticipant $own null: a new person, called $ownName
     * @param list<CompetitionParticipantRound> $takenOver the entries a substitute takes over with this answer
     *
     * @return array{plans: list<VenueTeamPlan>, unchanged: list<string>, alone: list<string>}
     *
     * @throws CompetitionParticipantNotFound
     * @throws VenueAnswerRefused
     */
    private function teams(
        OnlineCheckInRequest $request,
        AnswerVenueCheckInRequest $message,
        null|CompetitionParticipant $own,
        string $ownName,
        DateTimeImmutable $now,
        array $takenOver = [],
        null|CompetitionParticipant $replaced = null,
    ): array {
        if ($message->withoutPartners) {
            // They still want to play there, and have nobody
            return ['plans' => [], 'unchanged' => [], 'alone' => array_map(static fn (VenueTeam $team): string => $team->roundId, $request->teams())];
        }

        $byRound = [];

        foreach ($takenOver as $entry) {
            $byRound[$entry->round->id->toString()] = $entry;
        }

        return $this->teamPlanner->byHost($request->competition, $own, $ownName, $byRound, $replaced, $request->player, $request->teams(), $message->partners, $message->partnerNames, $now, $message->together);
    }

    /**
     * @throws CompetitionParticipantNotFound
     * @throws VenueAnswerRefused
     */
    private function substitute(OnlineCheckInRequest $request, AnswerVenueCheckInRequest $message, null|string $originalId, Player $host, DateTimeImmutable $now): VenueCheckInAnswer
    {
        if ($originalId === null) {
            throw new CompetitionParticipantNotFound();
        }

        $competition = $request->competition;
        $original = $this->participantRepository->getActiveOfCompetition($competition->id->toString(), $originalId);
        $this->participantRepository->refresh($original);

        if ($request->player !== null && $original->isConnectedTo($request->player)) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::SamePerson);
        }

        $roundIds = array_values(array_unique(array_map(strtolower(...), $message->roundIds)));

        if ($roundIds === []) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::NoRoundChosen);
        }

        $own = $this->rowToKeep($request);
        // Worked out again under the lock: a round that started or got a result meanwhile stays with the original
        $entries = array_values(array_filter(
            $this->venueSubstitution->remainingEntries($original, $own, $now),
            static fn (CompetitionParticipantRound $entry): bool => in_array($entry->round->id->toString(), $roundIds, true),
        ));

        if ($entries === []) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::NothingToHandOver);
        }

        $keepsARound = $this->venueSubstitution->keepsARound($original, $entries, $now);
        $newName = $own === null ? $this->nameOfNewPerson($request, $message->shownName) : $request->typedName;
        $teams = $this->teams($request, $message, $own, $newName, $now, $entries, $original);

        // Nothing has changed so far - from here on, the writes
        $substitute = $own ?? $this->newPerson($request, $newName);
        $this->confirm($request, $substitute, $now);

        // With the place gone the original may have nothing left but a wait in another round
        $this->roundRegistrations->entriesRemoved(...$entries);

        foreach ($entries as $entry) {
            $entry->handOverTo($substitute);
        }

        $this->roundRegistrations->entriesMade(...$entries);

        // The original keeps their row, their account link and the other rounds; with no round left, their personal link
        // opens nothing any more
        $replaced = [];

        if ($keepsARound === false && $original->onlineToken !== null) {
            $replaced[] = $original->onlineToken;
            $original->assignOnlineToken(OnlineToken::generate(), $now);
        }

        // Links that stay: the original's is about their next round now, the substitute's own about the one taken over
        $changed = array_values(array_filter([$keepsARound ? $original->onlineToken : null, $own?->onlineToken]));

        $made = $this->letIn($request, $substitute, $host, $now, $teams, created: $own === null, replaced: $original);

        return new VenueCheckInAnswer($substitute->id->toString(), $substitute->name, $replaced, someRoundsStayed: count($entries) < count($roundIds), changedTokens: [...$changed, ...$made->changedTokens], partners: $this->partners($substitute, $made, $teams['plans'], $now), endedRounds: $teams['unchanged'], leftAlone: $made->leftAlone);
    }

    /**
     * Whom they are in with now - also where the check-in said nothing or the host let in the person alone: never a partner
     * the host finds out about later
     *
     * @param list<VenueTeamPlan> $plans
     *
     * @return list<array{round: string, names: list<string>}>
     */
    private function partners(CompetitionParticipant $participant, VenueTeamsMade $made, array $plans, DateTimeImmutable $now): array
    {
        $others = $this->teamWriter->partnersOf($participant, $now);

        foreach ($plans as $plan) {
            unset($others[$plan->round->id->toString()]);
        }

        return [...$made->partners, ...array_values($others)];
    }

    /**
     * The participant a signed-in player already is here: their other rounds and their personal link stay theirs. For
     * "let in as a new person" without "instead of" only a row they made themselves - with an organiser's row the host
     * says they are not that person, and CompetitionSelfJoin lets go of it.
     */
    private function rowToKeep(OnlineCheckInRequest $request): null|CompetitionParticipant
    {
        if ($request->player === null) {
            return null;
        }

        $own = $this->venueSubstitution->ownRow($request->competition, $request->player);

        return $own !== null && ($request->isSubstitution() || $own->source === ParticipantSource::SelfJoined) ? $own : null;
    }

    /**
     * Whoever the host lets in is going, and a player's link to their row counts as confirmed
     */
    private function confirm(OnlineCheckInRequest $request, CompetitionParticipant $participant, DateTimeImmutable $now): void
    {
        if ($participant->effectiveRegistrationStatus() === RegistrationStatus::Waitlisted) {
            $participant->promoteFromWaitlist();
        }

        if ($request->player !== null) {
            $participant->confirmOnlineLink($now);
        }
    }

    /**
     * The name a new participant gets: the typed one, or what the host made of it. Refused while somebody at the event has
     * it already - the same name exactly as a check-in compares it (also with first and last name swapped)
     *
     * @throws VenueAnswerRefused
     */
    private function nameOfNewPerson(OnlineCheckInRequest $request, null|string $shownName): string
    {
        $given = VenueCheckInRepeat::normalized($shownName);
        $name = $given !== '' ? $given : $request->typedName;

        if (mb_strlen($name) > OnlineCheckInRequest::NAME_MAX_LENGTH) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::NameTooLong);
        }

        if ($this->nameMatcher->match($request->competition->id->toString(), $name)->exact !== []) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::NameTaken);
        }

        return $name;
    }

    /**
     * The person behind the request as a new row: a guest's own (the host added them), or the player's own
     */
    private function newPerson(OnlineCheckInRequest $request, string $name): CompetitionParticipant
    {
        $competition = $request->competition;
        $now = $this->clock->now();

        if ($request->player !== null) {
            $participant = $this->competitionSelfJoin->takeOwnRow($competition, $request->player, ParticipantLinkMethod::JoinLink);

            // Their profile's name, unless the host had to tell them apart from somebody
            if ($name !== $request->typedName) {
                $participant->updateName($name);
            }
        } else {
            $participant = new CompetitionParticipant(
                id: Uuid::uuid7(),
                name: $name,
                country: null,
                competition: $competition,
                source: ParticipantSource::Manual,
            );
            $this->participantRepository->save($participant);
        }

        if ($competition->registrationManaged && $participant->registrationStatus === null) {
            $participant->register(RegistrationStatus::Reserved, $now);
        }

        return $participant;
    }

    private function enterOpenSoloRounds(Competition $competition, CompetitionParticipant $participant, DateTimeImmutable $now): void
    {
        $made = [];

        foreach ($this->onlineRoundRepository->ofCompetition($competition->id->toString()) as $onlineRound) {
            $round = $onlineRound->round;

            if ($round->category !== RoundCategory::Solo || RoundClock::fromRound($round, $now)->hasEnded()) {
                continue;
            }

            if ($this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $round->id->toString()) === null) {
                $entry = new CompetitionParticipantRound(Uuid::uuid7(), $participant, $round);
                $this->participantRoundRepository->save($entry);
                $made[] = $entry;
            }
        }

        $this->roundRegistrations->entriesMade(...$made);
    }

    /**
     * @param array{plans: list<VenueTeamPlan>, unchanged: list<string>, alone: list<string>} $teams
     */
    private function letIn(
        OnlineCheckInRequest $request,
        CompetitionParticipant $participant,
        Player $host,
        DateTimeImmutable $now,
        array $teams,
        bool $created,
        null|CompetitionParticipant $replaced = null,
        bool $linkedAccount = false,
    ): VenueTeamsMade {
        if ($participant->onlineToken === null) {
            $participant->assignOnlineToken(OnlineToken::generate(), $now);
        }

        if ($participant->checkedInAt === null) {
            $participant->checkIn($now);
        }

        $request->accept($participant, $host, $now, $created, $replaced, $linkedAccount);
        $made = $this->teamWriter->write($teams['plans'], $participant, $request->player, byHost: true, typedAt: $request->createdAt, registration: $request->competition->registrationManaged ? RegistrationStatus::Reserved : null);
        $request->partnersAnswered($made->notMade, $teams['alone'], $made->cameWith);

        return $made;
    }
}
