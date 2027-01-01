<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionDivision;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundDivision;
use SpeedPuzzling\Web\Entity\CompetitionRoundRegistration;
use SpeedPuzzling\Web\Exceptions\RegistrationNotOpen;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\CompetitionTeamRegistration;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\TooManyTeammates;
use SpeedPuzzling\Web\Query\CountCompetitionRegistrations;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundDivisionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRegistrationRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRepository;
use SpeedPuzzling\Web\Results\CompetitionRegistrationCounts;
use SpeedPuzzling\Web\Results\PersonsRounds;
use SpeedPuzzling\Web\Results\RegistrationRound;
use SpeedPuzzling\Web\Results\RoundChoice;
use SpeedPuzzling\Web\Results\RoundChoicePlacement;
use SpeedPuzzling\Web\Results\RoundChoicePlan;
use SpeedPuzzling\Web\Results\RoundDivision;
use SpeedPuzzling\Web\Results\RoundPayment;
use SpeedPuzzling\Web\Results\RoundPayments;
use SpeedPuzzling\Web\Results\RoundRegistrant;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RegistrationAvailability;
use SpeedPuzzling\Web\Value\RegistrationDivisionQuestion;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use SpeedPuzzling\Web\Value\TeammateToRegister;
use SpeedPuzzling\Web\Value\TeamToRegister;

/**
 * Places in the rounds of an event where people choose their rounds (docs/features/competitions-management/
 * registration.md "Per round"): plan() decides and checks everything, apply() writes it. Every caller holds the event's
 * participants lock. A place is a CompetitionParticipantRound; whoever waits has only a CompetitionRoundRegistration.
 */
readonly final class RoundRegistrations
{
    public function __construct(
        private GetRegistrationRounds $getRegistrationRounds,
        private GetRoundRegistrations $getRoundRegistrations,
        private CountCompetitionRegistrations $countCompetitionRegistrations,
        private CompetitionRoundRegistrationRepository $registrationRepository,
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private CompetitionRoundDivisionRepository $roundDivisionRepository,
        private CompetitionTeamRepository $teamRepository,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private TeammateLeftNotifications $teammateLeft,
        private TeamRegistrations $teamRegistrations,
        private WholeTeamNotifications $wholeTeamNotifications,
    ) {
    }

    /**
     * @param null|CompetitionParticipant $participant null = somebody new, or a removed row that starts fresh
     * @param list<string> $addRoundIds rounds the person has already are left as they are
     * @param list<string> $cancelRoundIds rounds the person does not have are ignored
     * @param list<string> $recordedRoundIds rounds whose entry a removed row kept (CompetitionSelfJoin::roundsKeptByARecord())
     * @param null|CompetitionParticipant $leaving the name on the organiser's list they let go of with it: what they chose
     *     there themselves takes no place and no turn of theirs. A round they choose again goes on with them, with what they
     *     paid for it - nobody waiting is passed by that, and they do not pass themselves
     * @param list<string> $releasedPayments what they were told goes with it and said yes to (RoundPayment::$id) - a payment
     *     noted since is none of these, and is asked about first
     * @param array<string, TeamToRegister> $teams round id => who is in the pair or team, where one person registers the whole
     *     one. Nothing said = nothing known yet: its places are taken all the same
     *
     * @throws RegistrationNotOpen
     * @throws RoundRegistrationRefused
     * @throws TooManyTeammates
     */
    public function plan(
        Competition $competition,
        null|CompetitionParticipant $participant,
        array $addRoundIds,
        array $cancelRoundIds,
        null|string $divisionId,
        DateTimeImmutable $now,
        array $releasedPayments = [],
        array $recordedRoundIds = [],
        null|CompetitionParticipant $leaving = null,
        array $teams = [],
    ): RoundChoicePlan {
        $competitionId = $competition->id->toString();
        $rounds = $this->getRegistrationRounds->ofCompetition($competitionId);
        $mine = $participant !== null ? $this->getRoundRegistrations->ofParticipant($competitionId, $participant->id->toString()) : new PersonsRounds();
        $current = $mine->rounds;
        $theirs = $leaving !== null ? $this->getRoundRegistrations->ofParticipant($competitionId, $leaving->id->toString()) : new PersonsRounds();
        $had = $this->ownChoices($theirs, $rounds);
        $addRoundIds = array_values(array_unique(array_map(strtolower(...), $addRoundIds)));

        foreach ($had as $roundId => $registrant) {
            $rounds[$roundId] = $rounds[$roundId]->withoutOne($registrant->isWaiting());
        }

        // What goes with the name they let go of, and with each round they give back
        $lost = self::paymentsLostWith(array_diff_key($had, array_flip($addRoundIds)));

        $cancelled = [];
        foreach (array_unique(array_map(strtolower(...), $cancelRoundIds)) as $roundId) {
            if (isset($current[$roundId]) === false) {
                continue;
            }

            if ($current[$roundId]->isCancellable() === false || $rounds[$roundId]->isAhead === false) {
                throw new RoundRegistrationRefused(RoundRegistrationRefusal::CannotCancel);
            }

            // Whoever gives a pair or team back gives all of it back
            $lost = [...$lost, ...array_filter([$current[$roundId]->payment]), ...$current[$roundId]->team->ownPayments ?? []];
            $cancelled[] = $roundId;
        }

        /** @var list<RegistrationRound> $wanted */
        $wanted = [];
        foreach ($addRoundIds as $roundId) {
            if (isset($current[$roundId])) {
                continue;
            }

            $round = $rounds[$roundId] ?? null;

            if ($round === null || ($round->isOffered() === false && isset($had[$roundId]) === false)) {
                throw new RoundRegistrationRefused(RoundRegistrationRefusal::RoundNotOffered);
            }

            if ($round->teamPlaces !== null && count($teams[$roundId]->teammates ?? []) >= $round->teamPlaces) {
                throw new TooManyTeammates($round->teamPlaces);
            }

            $wanted[] = $round;
        }

        if ($wanted !== []) {
            // Publicly visible - checked by the handlers on the way in
            $availability = $competition->registrationAvailability($now, true);

            if ($availability !== RegistrationAvailability::Open) {
                throw new RegistrationNotOpen($availability);
            }
        } elseif ($current === [] && $mine->paidAhead === []) {
            throw new RoundRegistrationRefused(RoundRegistrationRefusal::NoRound);
        }

        $division = $this->division($competition, $wanted, $divisionId);

        // Somebody going already holds the event's spot; everybody else waits in every round while the event is full
        $isGoing = $participant?->isGoing() === true;
        $counts = $isGoing && array_all($wanted, static fn (RegistrationRound $round): bool => $round->teamPlaces === null) ? null : $this->countCompetitionRegistrations->of($competitionId)->withSeatsLeft(self::seatsLeftToTeams(array_diff_key($had, array_flip($addRoundIds))));
        $hasSpot = $isGoing || $counts->hasRoomPastTheWaitlist($competition->capacity, 1, $participant !== null ? 1 : 0) === true;
        $teamsWithSpots = $counts !== null && $hasSpot ? self::teamsWithSpots($wanted, $had, $counts, $competition->capacity, $isGoing, $participant !== null) : [];

        if (
            array_any($wanted, static fn (RegistrationRound $round): bool => $round->teamPlaces !== null
            && isset($had[$round->id])
            && $had[$round->id]->isWaiting() === false
            && ($hasSpot === false || (self::isAPlaceInNoTeam($had[$round->id]) && in_array($round->id, $teamsWithSpots, true) === false)))
        ) {
            // Their pair or team has its places, and there is none at the event for the captain under another name: a team
            // never waits with half of its people in the round. The same where they had only their own place, and the event
            // has no room for the rest of a team
            throw new RoundRegistrationRefused(RoundRegistrationRefusal::CannotCancel);
        }

        $added = array_map(
            fn (RegistrationRound $round): RoundChoicePlacement => new RoundChoicePlacement(
                $round,
                match (true) {
                    in_array($round->id, $recordedRoundIds, true) => null,
                    $hasSpot && isset($had[$round->id]) => $had[$round->id]->waitlistPosition,
                    $hasSpot && $round->isFull() === false && ($round->teamPlaces === null || in_array($round->id, $teamsWithSpots, true)) => null,
                    // The turn they had is kept, so is its number; a place they had becomes the turn they got it with
                    isset($had[$round->id]) => $had[$round->id]->waitlistPosition
                        ?? $this->getRoundRegistrations->positionOf($round->id, $had[$round->id]->registeredAt ?? $now),
                    default => $round->waiting + 1,
                },
                ($had[$round->id] ?? null)?->registeredAt,
                $teams[$round->id] ?? null,
            ),
            $wanted,
        );

        $kept = array_diff_key($current, array_flip($cancelled));
        $places = array_filter($kept, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting() === false);
        $waits = array_diff_key($kept, $places);
        $placed = array_filter($added, static fn (RoundChoicePlacement $placement): bool => $placement->isWaiting() === false);
        $isAhead = static fn (RoundRegistrant $registrant): bool => $rounds[$registrant->roundId]->isAhead;
        $holdsAPlace = $recordedRoundIds !== [] || $places !== [] || $placed !== [];
        $isWaiting = $waits !== [] || count($added) > count($placed);
        // The last one given back ends their own registration, and everything they paid with it
        $released = $holdsAPlace === false && $isWaiting === false && $participant?->source === ParticipantSource::SelfJoined
            ? self::once([...$mine->payments(), ...$lost])
            : $lost;

        if (self::isAgreedTo($released, $releasedPayments) === false) {
            throw new RoundRegistrationRefused(RoundRegistrationRefusal::Paid);
        }

        return new RoundChoicePlan(
            added: $added,
            cancelledRoundIds: $cancelled,
            division: $division,
            holdsAPlace: $holdsAPlace,
            waits: $isWaiting,
            released: $released,
            placesCount: count(array_filter($places, $isAhead)) + count($placed),
            waitsCount: count(array_filter($waits, $isAhead)) + count($added) - count($placed),
            keepsOthers: $kept !== [],
            wholeTeamRoundIds: array_values(array_filter($cancelled, static fn (string $roundId): bool => $current[$roundId]->team?->teamId !== null)),
        );
    }

    /**
     * Whether their own registration may end: everything they paid is among what they were told goes with it. On a name of the
     * organiser's list what they paid for stays with the name.
     *
     * @param list<string> $releasedPayments RoundPayment::$id
     */
    public function mayEnd(CompetitionParticipant $participant, array $releasedPayments): bool
    {
        if ($participant->source !== ParticipantSource::SelfJoined || $participant->competition->takesRegistrationsByRound() === false) {
            return true;
        }

        [$began, $rounds] = $this->whatEndsWithThem($participant);
        $lost = self::paymentsLostWith($rounds);

        return self::isAgreedTo(
            $began ? $lost : [...$this->registrationsOf($participant)->payments(), ...array_filter($lost, static fn (RoundPayment $payment): bool => $payment->isOfTeam)],
            $releasedPayments,
        );
    }

    /**
     * Somebody cancels after a round they have a place in began: that one stays theirs and so does the registration, the rounds
     * still ahead are given back - also one in a pair or team, the others stay in it. What the organiser recorded stays.
     * Asked after mayEnd(): it refuses nothing itself.
     *
     * @return bool false: nothing of theirs began, the whole registration may end
     */
    public function keepWhatBegan(CompetitionParticipant $participant): bool
    {
        if ($participant->competition->registrationManaged === false) {
            return false;
        }

        [$began, $ahead] = $this->whatEndsWithThem($participant);

        if ($began === false) {
            return false;
        }

        $registrations = $this->registrationsOf($participant);

        if ($participant->competition->takesRegistrationsByRound()) {
            $registrations->takePaymentsBack(self::paymentsOf($ahead));
        }

        $entries = [];

        foreach (array_keys($ahead) as $roundId) {
            $entry = $this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $roundId);

            if ($entry !== null && $this->isRecord($entry)) {
                continue;
            }

            $this->giveBack($registrations->find($roundId));

            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        $this->teammateLeft->leaves($participant, $entries);

        foreach ($entries as $entry) {
            $this->deleteEntry($entry, losesPayment: true);
        }

        return true;
    }

    /**
     * @return array{bool, array<string, RoundRegistrant>} whether a round they have a place in began; round id => what goes when
     *     they cancel - then only what they have in the rounds still ahead
     */
    private function whatEndsWithThem(CompetitionParticipant $participant): array
    {
        $competitionId = $participant->competition->id->toString();
        $theirs = $this->getRoundRegistrations->ofParticipant($competitionId, $participant->id->toString());
        $rounds = $this->getRegistrationRounds->ofCompetition($competitionId);

        if (array_all($theirs->places(), static fn (RoundRegistrant $registrant, string $roundId): bool => $rounds[$roundId]->isAhead)) {
            return [false, $theirs->rounds];
        }

        return [true, array_filter($theirs->rounds, static fn (string $roundId): bool => $rounds[$roundId]->isAhead, ARRAY_FILTER_USE_KEY)];
    }

    /**
     * Writes the plan on the person's row
     */
    public function apply(CompetitionParticipant $participant, RoundChoicePlan $plan, DateTimeImmutable $now): void
    {
        $registrations = $this->registrationsOf($participant);
        $registrations->takePaymentsBack($plan->released);
        $this->teamRegistrations->takePaymentsBack(array_values(array_filter($plan->released, static fn (RoundPayment $payment): bool => $payment->isOfTeam)));

        foreach ($plan->cancelledRoundIds as $roundId) {
            $this->giveBack($registrations->find($roundId));
            $this->cancelPlace($participant, $roundId, $now);
        }

        foreach ($plan->added as $placement) {
            $round = $this->round($placement->round->id);
            $division = $plan->division !== null && self::uses($placement->round, $plan->division) ? $plan->division : null;
            $registrations->of($round)->askFor($placement->isWaiting(), $division, $placement->askedAt ?? $now);

            if ($placement->isWaiting()) {
                // A place that came along from the name they let go of - the full event has none for them
                $this->removeEntry($participant, $placement->round->id);
                $this->teamRegistrations->wait($participant, $round, $placement->team, $now);
            } else {
                $this->entriesMade(...$this->teamRegistrations->takePlaces($this->enter($participant, $round, $division), $placement->team, $division, $now));
            }
        }

        $this->settleTheSpot($participant, $plan->holdsAPlace, $plan->waits, $registrations, $now);
    }

    /**
     * The registration ends with the plan (RoundChoicePlan::leavesNothing()), and the step that ends it knows of one person
     * only: the pairs and teams they give back go first, with everybody in them
     */
    public function cancelTeams(CompetitionParticipant $participant, RoundChoicePlan $plan, DateTimeImmutable $now): void
    {
        foreach ($plan->cancelledRoundIds as $roundId) {
            if ($plan->isOfWholeTeam($roundId)) {
                $this->teamRegistrations->takePaymentsBack(array_values(array_filter($plan->released, static fn (RoundPayment $payment): bool => $payment->isOfTeam)));
                $this->cancelPlace($participant, $roundId, $now);
            }
        }
    }

    /**
     * Whether they are going to the event follows from their rounds: with a place they are, with only waits left they are on
     * the event's waitlist - except somebody on the organiser's list, who is going because the organiser says so, and
     * somebody who paid. Asked after every change that takes a place, a payment or a round away.
     */
    private function settleTheSpot(CompetitionParticipant $participant, bool $hasAPlace, bool $waits, PersonsRoundRegistrations $registrations, DateTimeImmutable $now): void
    {
        $isWaitlisted = $participant->registrationStatus === RegistrationStatus::Waitlisted;

        if ($hasAPlace) {
            if ($isWaitlisted) {
                $participant->promoteFromWaitlist();
            }

            return;
        }

        if ($isWaitlisted === false && $waits && $participant->source === ParticipantSource::SelfJoined && $registrations->payments() === []) {
            $participant->waitForAPlace($participant->registeredAt ?? $now);
        }
    }

    /**
     * The place itself - the entry they have in the round already, when there is one. The division goes on a solo entry
     * only: in a pair or team round it is the team's.
     */
    private function enter(CompetitionParticipant $participant, CompetitionRound $round, null|CompetitionDivision $division): CompetitionParticipantRound
    {
        $entry = $this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $round->id->toString())
            ?? new CompetitionParticipantRound(Uuid::uuid7(), $participant, $round);

        if ($round->category === RoundCategory::Solo && $division !== null) {
            $entry->changeDivision($division);
        }

        $this->participantRoundRepository->save($entry);

        return $entry;
    }

    /**
     * The organiser gives them the places they wait for - the wait is over for good. Whoever waits with a whole pair or team
     * gets all of its places
     *
     * @param list<CompetitionRound> $rounds
     */
    public function givePlaces(CompetitionParticipant $participant, array $rounds): void
    {
        $registrations = $this->registrationsOf($participant);

        foreach ($rounds as $round) {
            $registration = $registrations->of($round);
            $registration->endWait();
            $this->entriesMade(...$this->teamRegistrations->takePlaces($this->enter($participant, $round, $registration->division), null, $registration->division, $this->clock->now()));
        }
    }

    /**
     * The organiser notes a payment for each of the rounds - for the whole pair or team where one person registers it
     *
     * @param list<CompetitionRound> $rounds places of theirs nothing pays for
     */
    public function markPaid(CompetitionParticipant $participant, array $rounds, DateTimeImmutable $now): void
    {
        $registrations = $this->registrationsOf($participant);

        foreach ($rounds as $round) {
            $team = $round->registersWholeTeams ? $this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $round->id->toString())?->team : null;

            if ($team !== null) {
                $this->teamRegistrations->pay($team, $now);
            } else {
                $registrations->of($round)->pay($now);
            }
        }
    }

    /**
     * The organiser takes these payments back
     *
     * @param list<RoundPayment> $payments
     * @param list<RoundPayment> $ofTeams what pays for the pairs and teams they are in
     */
    public function takePaymentsBack(CompetitionParticipant $participant, PersonsRounds $theirs, array $payments, DateTimeImmutable $now, array $ofTeams = []): void
    {
        $registrations = $this->registrationsOf($participant);
        $registrations->takePaymentsBack($payments);
        $this->teamRegistrations->takePaymentsBack($ofTeams);
        $this->settleTheSpot($participant, $theirs->places() !== [], $theirs->waits() !== [], $registrations, $now);
    }

    /**
     * @param list<CompetitionRound> $rounds places of theirs
     */
    public function checkIn(CompetitionParticipant $participant, array $rounds, DateTimeImmutable $now): void
    {
        $registrations = $this->registrationsOf($participant);

        foreach ($rounds as $round) {
            $registrations->of($round)->checkIn($now);
        }
    }

    /**
     * @param null|list<string> $roundIds null = "not here after all" for the whole event: for every round of theirs too, or a
     *     switch would say it again
     *
     * @return bool they are checked in for no round any more
     */
    public function undoCheckIn(CompetitionParticipant $participant, null|array $roundIds = null): bool
    {
        $registrations = $this->registrationsOf($participant)->ofRounds();

        foreach ($roundIds ?? array_keys($registrations) as $roundId) {
            ($registrations[$roundId] ?? null)?->undoCheckIn();
        }

        return array_all($registrations, static fn (CompetitionRoundRegistration $registration): bool => $registration->checkedInAt === null);
    }

    /**
     * The venue's host let them in - going, whatever they had - and takes it back: with only a wait they wait again
     */
    public function notLetInAfterAll(CompetitionParticipant $participant): void
    {
        if ($participant->competition->takesRegistrationsByRound() === false) {
            return;
        }

        // The places the check-in made are gone by now
        $this->entityManager->flush();
        $registrations = $this->registrationsOf($participant);
        $this->settleTheSpot(
            $participant,
            $this->participantRoundRepository->ofParticipant($participant->id->toString()) !== [],
            array_any($registrations->ofRounds(), static fn (CompetitionRoundRegistration $registration): bool => $registration->waitingSince !== null),
            $registrations,
            $this->clock->now(),
        );
    }

    /**
     * Entries made another way than by the registration - the sheet, a join link, a recorded result, advancing, a check-in
     * at the venue. Every maker of an entry tells it here (RoundEntryMakersTest).
     */
    public function entriesMade(CompetitionParticipantRound ...$entries): void
    {
        $this->entriesChanged(array_values($entries), []);
    }

    /**
     * ... and everybody who removes one, before or after the delete
     */
    public function entriesRemoved(CompetitionParticipantRound ...$entries): void
    {
        $this->entriesChanged([], array_values($entries));
    }

    /**
     * Whoever got a place is going, a solo entry gets the division they asked for, and a turn in the queue on another row of
     * the same player is over. Their own turn only rests under the place: taken out of the round again they wait where they
     * waited - and are on the event's waitlist when waits are all they have. No payment is touched: what a payment pays for
     * is worked out where it is read (RoundPayments). Nothing where people do not choose their rounds.
     *
     * @param list<CompetitionParticipantRound> $made
     * @param list<CompetitionParticipantRound> $removed
     * @param bool $teamsStay nobody leaves a pair or team registered as a whole by it: the same places go on with another row
     *     of the person, or the caller tells it when everything is written (teamsLeft())
     */
    public function entriesChanged(array $made, array $removed, bool $teamsStay = false): void
    {
        if ($teamsStay === false) {
            $this->leaveTeams($removed);
        }

        $this->peopleMoved($made, $removed);
    }

    /**
     * The captain writes somebody more down: the place was their pair's or team's already
     */
    public function addTeammate(CompetitionTeamRegistration $registration, CompetitionParticipant $captain, TeammateToRegister $teammate, DateTimeImmutable $now): void
    {
        $this->entriesMade($this->teamRegistrations->addTeammate($registration, $captain, $teammate, $now));
    }

    /**
     * Somebody's places in pairs or teams registered as a whole are given up. Each stays its team's, with what was paid for it
     *
     * @param list<CompetitionParticipantRound> $entries theirs, each in a team
     */
    public function giveTeamPlacesUp(CompetitionParticipant $person, array $entries, DateTimeImmutable $now): void
    {
        foreach ($entries as $entry) {
            $this->deleteEntry($entry);
        }

        $this->peopleMoved([], $entries);
        $this->teamRegistrations->gone($person, $entries, $now);
    }

    /**
     * @param list<CompetitionParticipant> $people whom captains wrote down
     */
    public function namesAreCorrected(array $people, DateTimeImmutable $at): void
    {
        $this->teamRegistrations->namesAreCorrected($people, $at);
    }

    public function handTeamOver(CompetitionTeamRegistration $registration, CompetitionParticipant $to): void
    {
        $this->teamRegistrations->handOver($registration, $to);
    }

    /**
     * People were put into other pairs or teams of the round, or into none. Asked after the change is written.
     *
     * @param array<array{CompetitionTeam, list<CompetitionParticipantRound>}> $left each team, and who was in it before
     */
    public function teamsLeft(array $left): void
    {
        foreach ($left as [$team, $entries]) {
            $this->teamRegistrations->left($team, $entries);
        }
    }

    /**
     * Somebody is removed from the event's list - with their places, for when they come back. Asked after it is written.
     */
    public function personIsRemoved(CompetitionParticipant $participant): void
    {
        if ($participant->competition->takesRegistrationsByRound()) {
            $this->teamRegistrations->removed($this->participantRoundRepository->ofParticipant($participant->id->toString()));
        }
    }

    /**
     * The organiser dissolves the pair or team - its people stay in the round
     *
     * @param list<CompetitionParticipantRound> $members
     */
    public function teamIsDissolved(CompetitionTeam $team, array $members): void
    {
        $this->teamRegistrations->dissolved($team, $members);
    }

    /**
     * @param list<CompetitionParticipantRound> $removed
     */
    private function leaveTeams(array $removed): void
    {
        $teams = [];

        foreach ($removed as $entry) {
            if ($entry->team !== null && $entry->round->registersWholeTeams) {
                $teams[$entry->team->id->toString()][] = $entry;
            }
        }

        foreach ($teams as $entries) {
            assert($entries[0]->team !== null);
            $this->teamRegistrations->left($entries[0]->team, $entries);
        }
    }

    /**
     * @param list<CompetitionParticipantRound> $made
     * @param list<CompetitionParticipantRound> $removed
     */
    private function peopleMoved(array $made, array $removed): void
    {
        $isByRound = static fn (CompetitionParticipantRound $entry): bool => $entry->round->competition->takesRegistrationsByRound();
        $made = array_values(array_filter($made, $isByRound));
        $removed = array_values(array_filter($removed, static fn (CompetitionParticipantRound $entry): bool => $isByRound($entry) && $entry->participant->isDeleted() === false));

        $waiting = $made !== [] ? $this->registrationRepository->waitingInRounds(array_map(static fn (CompetitionParticipantRound $entry): CompetitionRound => $entry->round, $made)) : [];
        /** @var array<string, true> $placed */
        $placed = [];

        foreach ($made as $entry) {
            $participant = $entry->participant;
            $placed[$participant->id->toString()] = true;

            foreach ($waiting as $registration) {
                if ($registration->round?->id->equals($entry->round->id) !== true) {
                    continue;
                }

                if ($registration->participant->id->equals($participant->id)) {
                    $this->giveAskedDivision($entry, $registration->division);
                } elseif ($participant->player !== null && $registration->participant->isConnectedTo($participant->player)) {
                    $this->giveBack($registration);
                }
            }

            if ($participant->registrationStatus === RegistrationStatus::Waitlisted) {
                $participant->promoteFromWaitlist();
            }
        }

        /** @var array<string, CompetitionParticipant> $left */
        $left = [];

        foreach ($removed as $entry) {
            if (isset($placed[$entry->participant->id->toString()]) === false && $entry->participant->source === ParticipantSource::SelfJoined) {
                $left[$entry->participant->id->toString()] = $entry->participant;
            }
        }

        if ($left === []) {
            return;
        }

        $registrations = $this->registrationRepository->ofParticipants(array_values($left));
        $entries = $this->participantRoundRepository->ofParticipants(array_values($left));

        foreach ($left as $participantId => $participant) {
            $theirs = $registrations[$participantId] ?? [];
            $this->settleTheSpot(
                $participant,
                array_udiff($entries[$participantId] ?? [], $removed, static fn (CompetitionParticipantRound $one, CompetitionParticipantRound $other): int => $one->id->compareTo($other->id)) !== [],
                array_any($theirs, static fn (CompetitionRoundRegistration $registration): bool => $registration->waitingSince !== null),
                new PersonsRoundRegistrations($participant, $theirs, $this->registrationRepository),
                $this->clock->now(),
            );
        }
    }

    /**
     * The event starts asking for rounds. Payments of rounds are where they were left - neither more nor fewer. Only "paid"
     * the organiser noted for the whole event meanwhile is turned into payments of rounds: one for every place nothing pays
     * for, or one for the next round when they have none - after this, "paid" is never said of the event. Whoever is on the
     * event's waitlist but was put into a round for later waits for that round, in the event's order.
     */
    public function takeOverFromEvent(Competition $competition, DateTimeImmutable $now): void
    {
        $registrations = $this->registrationRepository->ofCompetition($competition);
        $entries = $this->entriesByPerson($competition);

        foreach ($this->participantRepository->everybodyOf($competition) as $participant) {
            $participantId = $participant->id->toString();
            $own = new PersonsRoundRegistrations($participant, $registrations[$participantId] ?? [], $this->registrationRepository);
            $theirs = $entries[$participantId] ?? [];

            if ($participant->registrationStatus === RegistrationStatus::Waitlisted) {
                $this->waitInsteadOfEntries($participant, $own, $theirs);

                continue;
            }

            if ($participant->registrationStatus === RegistrationStatus::Paid) {
                $this->takeOverPayment($participant, $own, $theirs, $now);
                $participant->unmarkPaid();
            }

            if ($participant->checkedInAt !== null && $theirs !== [] && array_all($own->ofRounds(), static fn (CompetitionRoundRegistration $registration): bool => $registration->checkedInAt === null)) {
                foreach ($theirs as $entry) {
                    $own->of($entry->round)->checkIn($participant->checkedInAt);
                }
            }
        }
    }

    /**
     * ... and stops asking: whoever owes nothing is paid for the event, here = checked in for any round, or at the event
     * already (the online venue). Payments and check-ins stay on the rounds, for when the choice is switched on again; nobody
     * waits for a round any more.
     */
    public function handBackToEvent(Competition $competition, DateTimeImmutable $now): void
    {
        $people = $this->getRoundRegistrations->ofCompetition($competition->id->toString());

        foreach ($this->registrationRepository->ofCompetition($competition) as $participantId => $registrations) {
            $participant = $registrations[0]->participant;
            $theirs = $people[$participantId] ?? new PersonsRounds();
            $checkedIn = [];

            foreach ($registrations as $registration) {
                $registration->waitingSince !== null && isset($theirs->places()[$registration->round?->id->toString() ?? '']) === false
                    ? $this->giveBack($registration)
                    : $registration->endWait();

                if ($registration->checkedInAt !== null) {
                    $checkedIn[] = $registration->checkedInAt;
                }
            }

            if ($theirs->isPaid()) {
                $participant->markPaid($theirs->lastPaidAt() ?? $now);
            }

            if ($checkedIn !== [] && $participant->checkedInAt === null && $participant->isDeleted() === false) {
                $participant->checkIn(min($checkedIn));
            }
        }
    }

    /**
     * The organiser takes back "paid" of the event while people do not choose their rounds: when it came from the rounds
     * (handBackToEvent()), it is taken back there too. Call before the event's own is.
     */
    public function takeBackPaymentOf(CompetitionParticipant $participant): void
    {
        $registrations = $this->registrationsOf($participant);

        if (self::cameFromTheRounds($participant, $registrations)) {
            $registrations->takePaymentsBack($registrations->payments());
        }
    }

    /**
     * The round is about to be deleted, and the places and waits people have in it go with it - what they paid stays theirs,
     * for another round. Whoever waited only for it, by their own registration, has nothing left at the event: they are
     * returned for the caller to remove.
     *
     * @return list<CompetitionParticipant>
     */
    public function roundIsGoing(CompetitionRound $round, DateTimeImmutable $now): array
    {
        $left = [];
        $people = $this->getRoundRegistrations->ofCompetition($round->competition->id->toString());
        $here = [];

        // Whoever was put into it by hand has a place and nothing noted of it
        foreach ([...$this->registrationRepository->ofRound($round), ...$this->participantRoundRepository->findByRound($round)] as $placeOrRegistration) {
            if ($placeOrRegistration->participant->isDeleted() === false) {
                $here[$placeOrRegistration->participant->id->toString()] = $placeOrRegistration->participant;
            }
        }

        $this->teamRegistrations->roundIsGoing($round);
        $registrations = $this->registrationRepository->ofParticipants(array_values($here));
        $this->forgetRound($round);

        foreach ($here as $participant) {
            $theirs = $people[$participant->id->toString()] ?? new PersonsRounds();
            $isElsewhere = static fn (RoundRegistrant $registrant): bool => $registrant->roundId !== $round->id->toString();
            $isLeftWithNothing = array_any($theirs->rounds, $isElsewhere) === false && $theirs->payments() === [];
            // Somebody a captain wrote down is at the event with their team only
            $cameForThis = ($theirs->rounds[$round->id->toString()] ?? null)?->isOnlyWaiting === true || $participant->source === ParticipantSource::TeamRegistration;

            if ($isLeftWithNothing && $cameForThis && array_all($registrations[$participant->id->toString()] ?? [], static fn (CompetitionRoundRegistration $noted): bool => $noted->paidAt === null)) {
                $left[] = $participant;

                continue;
            }

            $this->settleTheSpot(
                $participant,
                array_any($theirs->places(), $isElsewhere),
                array_any($theirs->waits(), $isElsewhere),
                new PersonsRoundRegistrations($participant, $registrations[$participant->id->toString()] ?? [], $this->registrationRepository),
                $now,
            );
        }

        return $left;
    }

    /**
     * The round leaves the event: what people paid for it stays theirs, everything else noted of it is gone
     */
    public function forgetRound(CompetitionRound $round): void
    {
        foreach ($this->registrationRepository->ofRound($round) as $registration) {
            if ($registration->paidAt !== null) {
                $registration->letGoOfTheRound();
            } else {
                $this->registrationRepository->delete($registration);
            }
        }

        $this->teamRegistrations->forgetRound($round);
    }

    /**
     * Somebody lets go of a name on the organiser's list, whose own rounds stay the organiser's: what the person asked for
     * themselves in rounds still ahead is given back. A place they cannot give back (in a pair or team, with a result) stays
     * with the name, but is nobody's own choice any more and nobody waits under it.
     *
     * @param bool $withPayments they said yes to what they paid for these too - otherwise a paid place stays with the name,
     *     for the organiser to sort out
     * @param list<string> $exceptRoundIds these go on with them (moveOwnChoices())
     * @param list<string> $placesKept rounds whose place the organiser uses in the same step - like one in a pair
     */
    public function releaseOwnChoices(CompetitionParticipant $participant, bool $withPayments, array $exceptRoundIds = [], array $placesKept = []): void
    {
        $theirs = $this->getRoundRegistrations->ofParticipant($participant->competition->id->toString(), $participant->id->toString());
        $own = array_filter(
            array_diff_key($this->ownChoices($theirs, $this->getRegistrationRounds->ofCompetition($participant->competition->id->toString())), array_flip([...$exceptRoundIds, ...$placesKept])),
            static fn (RoundRegistrant $registrant): bool => $withPayments || $registrant->paymentLostWithIt() === null,
        );
        $registrations = $this->registrationsOf($participant);

        foreach ($theirs->places() as $roundId => $registrant) {
            if (($registrant->isFixed || in_array($roundId, $placesKept, true)) && $registrant->isPaid() === false) {
                $registration = $registrations->find($roundId);

                if ($registration?->waitingSince !== null) {
                    // A place got by hand, with the turn of a whole team resting under it
                    $this->teamRegistrations->turnGivenBack($participant, $registration->round);
                }

                $registration?->leaveToTheOrganiser();
            }
        }

        // One the organiser noted for another round of the name stays with it
        $registrations->takePaymentsBack(array_values(array_filter(
            self::paymentsOf($own),
            static fn (RoundPayment $payment): bool => $payment->roundId !== null && $registrations->find($payment->roundId)?->registeredAt !== null,
        )));

        foreach (array_keys($own) as $roundId) {
            $this->giveBack($registrations->find($roundId));
            $this->removeEntry($participant, $roundId, losesPayment: $withPayments);
        }

        // What is left on the name is read again (moveOwnChoices())
        $this->entityManager->flush();
    }

    /**
     * These people are about to lose the player they are linked to, by somebody else's hand (the sheet, the venue's host, the
     * account is deleted): what the player asked for themselves goes, but for what is paid - that only where the player said
     * yes to it (a claim the organiser approves).
     *
     * @param list<CompetitionParticipant> $participants
     * @param array<string, list<string>> $placesKept participant id => rounds whose place is used in the same step
     */
    public function releaseOwnChoicesOf(array $participants, bool $withPayments = false, array $placesKept = []): void
    {
        $participants = array_values(array_filter($participants, static fn (CompetitionParticipant $participant): bool => $participant->competition->takesRegistrationsByRound() && $participant->isDeleted() === false));
        $asked = array_filter(
            $this->registrationRepository->ofParticipants($participants),
            static fn (array $registrations): bool => array_any($registrations, static fn (CompetitionRoundRegistration $registration): bool => $registration->registeredAt !== null),
        );

        foreach ($participants as $participant) {
            if (isset($asked[$participant->id->toString()])) {
                $this->releaseOwnChoices($participant, $withPayments, placesKept: $placesKept[$participant->id->toString()] ?? []);
            }
        }
    }

    /**
     * After releaseOwnChoicesOf(), when the account is deleted
     *
     * @return list<string> people of the lists whose name came from this account and who are not at the event any more: a captain
     *     picked it for a place nobody took
     */
    public function accountIsGoing(Player $player): array
    {
        $this->teamRegistrations->accountIsGoing($player);
        // The captain is told without a name: it goes with the account. Nothing of a round that began
        $isAhead = fn (CompetitionRound $round): bool => ($this->getRegistrationRounds->ofCompetition($round->competition->id->toString())[$round->id->toString()] ?? null)?->isAhead === true;

        foreach ($this->teamRegistrations->takenBy($player) as [$person, $entry]) {
            if ($isAhead($entry->round)) {
                $this->wholeTeamNotifications->notPlaying($person, [$entry], isAccountGoing: true);
            }
        }

        $gone = [];

        foreach ($this->teamRegistrations->askedAndNotTaken($player) as [$person, $entries]) {
            if ($entries !== []) {
                $this->wholeTeamNotifications->notPlaying($person, array_values(array_filter($entries, static fn (CompetitionParticipantRound $entry): bool => $isAhead($entry->round))), isAccountGoing: true);
                $this->giveTeamPlacesUp($person, $entries, $this->clock->now());
            }

            if ($person->isDeleted()) {
                $gone[] = $person->id->toString();
            }
        }

        return $gone;
    }

    /**
     * The same person goes on with another row (a partner's invitation, the venue's host, "Not on the list?"): what they
     * chose themselves comes along - the place or the turn in the queue - and what they paid, but for a place that stays with
     * the old name. In a round the other row is in already, their turn rests under that place.
     */
    public function moveOwnChoices(CompetitionParticipant $from, CompetitionParticipant $to): void
    {
        $theirs = $this->getRoundRegistrations->ofParticipant($from->competition->id->toString(), $from->id->toString());
        $own = $this->ownChoices($theirs, $this->getRegistrationRounds->ofCompetition($from->competition->id->toString()));
        $old = $this->registrationsOf($from);
        $new = $this->registrationsOf($to);
        $payments = [...self::paymentsOf($own), ...array_filter(
            $theirs->paidAhead,
            // On a name of the organiser's list: for a round they had asked for themselves
            static fn (RoundPayment $payment): bool => $from->source === ParticipantSource::SelfJoined || $old->find($payment->roundId ?? '')?->registeredAt !== null,
        )];
        $hasAPlace = false;

        foreach ($own as $roundId => $registrant) {
            $round = $this->round($roundId);
            $registration = $new->of($round);
            $registration->takeOver($old->of($round));

            if ($registrant->isWaiting() === false) {
                $this->goOnInTheRound($from, $to, $round, $registration->division);
                $hasAPlace = true;
            } else {
                $this->teamRegistrations->goesOnAs($from, $to, $round);
            }
        }

        foreach ($payments as $payment) {
            $same = $payment->roundId !== null ? $new->of($this->round($payment->roundId)) : null;

            if ($same !== null && $same->paidAt === null) {
                $same->pay($payment->paidAt);
            } else {
                // Paid for on both rows: two payments
                $new->payWithoutRound($payment->paidAt);
            }
        }

        $old->takePaymentsBack($payments);

        if (($hasAPlace || $payments !== []) && $to->registrationStatus === RegistrationStatus::Waitlisted) {
            $to->promoteFromWaitlist();
        }

        // Whether the old row is still used is asked of the database next (CompetitionSelfJoin)
        $this->entityManager->flush();
    }

    /**
     * The places in rounds that have begun go along when somebody takes over another name (RoundsGoingAlong), and with each
     * what is noted of it: that they asked for it, that they are here, and the payment that pays for it. Called before the
     * entries change hands.
     *
     * @param list<string> $roundIds
     */
    public function movePlacesOfBegunRounds(CompetitionParticipant $from, CompetitionParticipant $to, array $roundIds): void
    {
        if ($from->competition->takesRegistrationsByRound() === false) {
            return;
        }

        $theirs = $this->getRoundRegistrations->ofParticipant($from->competition->id->toString(), $from->id->toString());
        $old = $this->registrationsOf($from);
        $new = $this->registrationsOf($to);
        $payments = [];

        foreach ($roundIds as $roundId) {
            $round = $this->round($roundId);
            $noted = $old->find($roundId);
            $payment = ($theirs->rounds[$roundId] ?? null)?->payment;

            if ($noted !== null) {
                $new->of($round)->takeOver($noted);
            }

            $this->teamRegistrations->goesOnAs($from, $to, $round);

            if ($payment === null) {
                continue;
            }

            $payments[] = $payment;

            if ($new->of($round)->paidAt === null) {
                $new->of($round)->pay($payment->paidAt);
            } else {
                // Paid for on both rows: two payments
                $new->payWithoutRound($payment->paidAt);
            }
        }

        $old->takePaymentsBack($payments);

        if ($to->registrationStatus === RegistrationStatus::Waitlisted) {
            $to->promoteFromWaitlist();
        }
    }

    /**
     * Somebody takes over another name that is in the round of their pair or team already: that is one place, in the team. When
     * the name is in another pair or team there, theirs goes on without them - and what was paid for one that ends by it is
     * the name's
     */
    public function goOnInTeamsAs(CompetitionParticipant $from, CompetitionParticipant $to): void
    {
        if ($from->competition->takesRegistrationsByRound() === false) {
            return;
        }

        foreach ($this->participantRoundRepository->ofParticipant($from->id->toString()) as $entry) {
            if ($entry->team !== null && $entry->round->registersWholeTeams && $this->participantRoundRepository->findOfParticipantInRound($to->id->toString(), $entry->round->id->toString()) !== null) {
                // Their turn, when one rests under this place, goes its own way: with moveOwnChoices(), or it is given up
                $this->goOnInTheTeam($entry, $to, withTheirTurn: false);
            }
        }
    }

    /**
     * Their own registration ends and they said yes to losing what they paid with it. The organiser's record says "Paid on …,
     * before the registration was cancelled" (CompetitionParticipant::$paidAt). The pairs and teams they registered go on
     * without them.
     */
    public function endPayments(CompetitionParticipant $participant): void
    {
        if ($participant->competition->takesRegistrationsByRound()) {
            $this->teamRegistrations->leavesTheEvent($participant, $this->participantRoundRepository->ofParticipant($participant->id->toString()));
        }

        if ($participant->competition->registrationManaged === false || ($participant->competition->registrationByRound === false && $participant->registrationStatus !== RegistrationStatus::Paid)) {
            // The card says nothing of payments of rounds here - these are still theirs when the choice is on again
            return;
        }

        $registrations = $this->registrationsOf($participant);
        $payments = $registrations->payments();

        if ($payments !== []) {
            $participant->rememberEarlierPayment(array_last($payments)->paidAt);
            $registrations->takePaymentsBack($payments);
        }
    }

    /**
     * A removed registration comes back (the person registers again): the places it still had were given up with it, also
     * one in a pair or team - the others stay in it. An entry holding a result or an online record stays: it is the
     * organiser's record, and registering for that round again uses it (enter()).
     */
    public function forgetEarlierPlaces(CompetitionParticipant $participant): void
    {
        $this->forgetEarlierRegistrations($participant);

        foreach ($this->participantRoundRepository->ofParticipant($participant->id->toString()) as $entry) {
            if ($this->isRecord($entry) === false) {
                $this->deleteEntry($entry);
            }
        }

        // Deleted before the new places are written: Doctrine inserts first, and a place is unique per person and round
        $this->entityManager->flush();
    }

    public function forgetEarlierRegistrations(CompetitionParticipant $participant): void
    {
        foreach ($this->registrationsOf($participant)->ofRounds() as $registration) {
            $this->giveBack($registration);
        }
    }

    /**
     * Whether the organiser noted a payment of a round for them
     */
    public function hasPayment(CompetitionParticipant $participant): bool
    {
        return $participant->competition->takesRegistrationsByRound() && $this->registrationsOf($participant)->payments() !== [];
    }

    /**
     * Whether a place of theirs is still to be paid, after a change - what the e-mails ask of them
     */
    public function owes(CompetitionParticipant $participant): bool
    {
        $this->entityManager->flush();

        return $this->getRoundRegistrations->ofParticipant($participant->competition->id->toString(), $participant->id->toString())->owes();
    }

    public function round(string $roundId): CompetitionRound
    {
        $round = $this->entityManager->find(CompetitionRound::class, $roundId);
        assert($round !== null);

        return $round;
    }

    /** Everything noted of the person, loaded once for the change being made */
    private function registrationsOf(CompetitionParticipant $participant): PersonsRoundRegistrations
    {
        return new PersonsRoundRegistrations(
            $participant,
            $this->registrationRepository->ofParticipants([$participant])[$participant->id->toString()] ?? [],
            $this->registrationRepository,
        );
    }

    /**
     * What the person chose themselves and may still give back
     *
     * @param array<string, RegistrationRound> $rounds
     *
     * @return array<string, RoundRegistrant> round id => their place or wait
     */
    private function ownChoices(PersonsRounds $theirs, array $rounds): array
    {
        return new RoundChoice($rounds, $theirs)->ownChoices();
    }

    private static function isAPlaceInNoTeam(RoundRegistrant $registrant): bool
    {
        return $registrant->isWaiting() === false && $registrant->team === null;
    }

    /**
     * Of the pairs and teams wanted, the ones the event has room for - each needs a spot for everybody besides its captain,
     * one after another, and none that belongs to somebody waiting
     *
     * @param list<RegistrationRound> $wanted
     * @param array<string, RoundRegistrant> $had what comes along from another name has its spots
     *
     * @return list<string> round ids
     */
    private static function teamsWithSpots(array $wanted, array $had, CompetitionRegistrationCounts $counts, null|int $capacity, bool $isGoing, bool $isOnTheList): array
    {
        $taken = $isGoing ? 0 : 1;
        $fitting = [];

        foreach ($wanted as $round) {
            $hadOne = $had[$round->id] ?? null;

            // A place of theirs that is in no team (any more) becomes a whole team under the new name
            if ($round->teamPlaces === null || ($hadOne === null ? $round->isFull() : self::isAPlaceInNoTeam($hadOne) === false)) {
                continue;
            }

            if ($counts->hasRoomPastTheWaitlist($capacity, $taken + $round->teamPlaces - 1, $isGoing === false && $isOnTheList ? 1 : 0)) {
                $taken += $round->teamPlaces - 1;
                $fitting[] = $round->id;
            }
        }

        return $fitting;
    }

    /**
     * The name they let go of stays on the organiser's list, and its seat in a pair or team stays the team's: somebody else
     * can take it. With nobody left in the team its other seats are free.
     *
     * @param array<string, RoundRegistrant> $leaving
     */
    private static function seatsLeftToTeams(array $leaving): int
    {
        $seats = 0;

        foreach ($leaving as $registrant) {
            $team = $registrant->team;

            if ($team?->teamId !== null) {
                $seats += $team->people > 1 ? (int) ($team->people <= $team->places) : 1 - max(1, $team->places);
            }
        }

        return $seats;
    }

    /**
     * What goes when they leave these rounds: their own payments, and the one of a pair or team that ends without them
     *
     * @param array<RoundRegistrant> $registrants
     *
     * @return list<RoundPayment>
     */
    private static function paymentsLostWith(array $registrants): array
    {
        return array_values(array_filter(array_map(static fn (RoundRegistrant $registrant): null|RoundPayment => $registrant->paymentLostWithIt(), $registrants)));
    }

    /**
     * @param list<RoundPayment> $payments
     *
     * @return list<RoundPayment>
     */
    private static function once(array $payments): array
    {
        $byId = [];

        foreach ($payments as $payment) {
            $byId[$payment->id] ??= $payment;
        }

        return array_values($byId);
    }

    /** They give a round back - and with a turn in its queue what they wrote down of their pair or team */
    private function giveBack(null|CompetitionRoundRegistration $registration): void
    {
        if ($registration?->waitingSince !== null) {
            $this->teamRegistrations->turnGivenBack($registration->participant, $registration->round);
        }

        $registration?->giveBack();
    }

    /** Their own entry, or the whole pair or team they registered */
    private function cancelPlace(CompetitionParticipant $participant, string $roundId, DateTimeImmutable $now): void
    {
        $entry = $this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $roundId);

        if ($entry?->team !== null && $entry->round->registersWholeTeams) {
            $this->wholeTeamNotifications->cancelled($entry->team, $participant);
            $this->peopleMoved([], array_values(array_filter(
                $this->teamRegistrations->cancel($entry->team, $now),
                static fn (CompetitionParticipantRound $other): bool => $other->participant !== $participant,
            )));
        } elseif ($entry !== null) {
            $this->participantRoundRepository->delete($entry);
        }
    }

    /**
     * The same person goes on with another row in a round they have a place in. A place in the pair or team they registered
     * stays the same entry, with its team
     */
    private function goOnInTheRound(CompetitionParticipant $from, CompetitionParticipant $to, CompetitionRound $round, null|CompetitionDivision $division): void
    {
        $entry = $this->participantRoundRepository->findOfParticipantInRound($from->id->toString(), $round->id->toString());

        if ($entry?->team !== null && $round->registersWholeTeams) {
            $this->goOnInTheTeam($entry, $to, withTheirTurn: true);

            return;
        }

        $this->removeEntry($from, $round->id->toString());
        $this->enter($to, $round, $division);
    }

    private function goOnInTheTeam(CompetitionParticipantRound $entry, CompetitionParticipant $to, bool $withTheirTurn): void
    {
        $team = $entry->team;
        assert($team !== null);
        $there = $this->participantRoundRepository->findOfParticipantInRound($to->id->toString(), $entry->round->id->toString());

        if ($there?->team !== null) {
            $this->teamRegistrations->left($team, [$entry], payer: $to);
            $this->participantRoundRepository->delete($entry);

            return;
        }

        $this->teamRegistrations->goesOnAs($entry->participant, $to, $entry->round, $withTheirTurn);

        if ($there === null) {
            $entry->handOverTo($to);
        } else {
            $there->assignToTeam($team);
            $this->participantRoundRepository->delete($entry);
        }
    }

    /**
     * @param array<RoundRegistrant> $registrants
     *
     * @return list<RoundPayment>
     */
    private static function paymentsOf(array $registrants): array
    {
        return array_values(array_filter(array_map(static fn (RoundRegistrant $registrant): null|RoundPayment => $registrant->payment, $registrants)));
    }

    /**
     * @param list<RoundPayment> $payments
     * @param list<string> $agreed
     */
    private static function isAgreedTo(array $payments, array $agreed): bool
    {
        return array_all($payments, static fn (RoundPayment $payment): bool => in_array($payment->id, $agreed, true));
    }

    /**
     * "Paid" of the event says what the rounds say (handBackToEvent()) - not something the organiser noted since
     */
    private static function cameFromTheRounds(CompetitionParticipant $participant, PersonsRoundRegistrations $registrations): bool
    {
        $last = array_last($registrations->payments());

        return $last !== null && $last->paidAt == $participant->paidAt;
    }

    /**
     * @param list<CompetitionParticipantRound> $entries the first place first
     */
    private function takeOverPayment(CompetitionParticipant $participant, PersonsRoundRegistrations $registrations, array $entries, DateTimeImmutable $now): void
    {
        if (self::cameFromTheRounds($participant, $registrations)) {
            return;
        }

        $places = array_map(static fn (CompetitionParticipantRound $entry): string => $entry->round->id->toString(), $entries);
        $paid = RoundPayments::of($places, $registrations->payments())->ofPlaces;
        $paidAt = $participant->paidAt ?? $now;

        foreach ($entries as $entry) {
            if (isset($paid[$entry->round->id->toString()]) === false) {
                $registrations->of($entry->round)->pay($paidAt);
            }
        }

        if ($entries === [] && $registrations->payments() === []) {
            $registrations->payWithoutRound($paidAt);
        }
    }

    /**
     * On the event's waitlist, and in rounds "for when they get a spot": they wait for those rounds. With a result or an
     * online record they play already.
     *
     * @param list<CompetitionParticipantRound> $entries
     */
    private function waitInsteadOfEntries(CompetitionParticipant $participant, PersonsRoundRegistrations $registrations, array $entries): void
    {
        if (array_any($entries, $this->isRecord(...))) {
            $participant->promoteFromWaitlist();

            return;
        }

        foreach ($entries as $entry) {
            $registrations->of($entry->round)->waitSince($participant->registeredAt ?? $this->clock->now(), $entry->division);
            $this->teamRegistrations->wait($participant, $entry->round, null, $this->clock->now());
            $this->deleteEntry($entry);
        }
    }

    /** A result or an online record on it: the organiser's, never deleted by a registration */
    private function isRecord(CompetitionParticipantRound $entry): bool
    {
        return $entry->hasOfficialData() || $entry->team?->hasOfficialData() === true || $this->participantRoundRepository->hasOnlineRecord($entry);
    }

    /**
     * @param bool $losesPayment they said yes to losing what was paid for the pair or team that ends without them
     */
    private function deleteEntry(CompetitionParticipantRound $entry, bool $losesPayment = false): void
    {
        $team = $entry->team;

        if ($team !== null) {
            $this->teamRegistrations->left($team, [$entry], $losesPayment);
            $team->letGoOfOnlineCaptain($entry);

            if (array_all($this->participantRoundRepository->findByTeam($team), static fn (CompetitionParticipantRound $member): bool => $member === $entry || $member->team === null)) {
                $this->teamRepository->delete($team);
            }
        }

        $this->participantRoundRepository->delete($entry);
    }

    private function giveAskedDivision(CompetitionParticipantRound $entry, null|CompetitionDivision $division): void
    {
        if ($division === null || $entry->division !== null || $entry->round->category !== RoundCategory::Solo) {
            return;
        }

        if (array_any($this->roundDivisionRepository->ofRound($entry->round), static fn (CompetitionRoundDivision $used): bool => $used->division->id->equals($division->id))) {
            $entry->changeDivision($division);
        }
    }

    /**
     * @return array<string, list<CompetitionParticipantRound>> participant id => their entries, the first place first
     */
    private function entriesByPerson(Competition $competition): array
    {
        $entries = $this->participantRoundRepository->ofCompetition($competition);
        usort($entries, static fn (CompetitionParticipantRound $one, CompetitionParticipantRound $other): int => $one->id->compareTo($other->id));
        $people = [];

        foreach ($entries as $entry) {
            $people[$entry->participant->id->toString()][] = $entry;
        }

        return $people;
    }

    private function removeEntry(CompetitionParticipant $participant, string $roundId, bool $losesPayment = false): void
    {
        $entry = $this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $roundId);

        if ($entry?->team !== null && $entry->round->registersWholeTeams) {
            $this->deleteEntry($entry, $losesPayment);
        } elseif ($entry !== null) {
            $this->participantRoundRepository->delete($entry);
        }
    }

    /**
     * @param list<RegistrationRound> $rounds
     *
     * @throws RoundRegistrationRefused
     */
    private function division(Competition $competition, array $rounds, null|string $divisionId): null|CompetitionDivision
    {
        $asks = $competition->registrationDivisionQuestion !== RegistrationDivisionQuestion::Off
            && array_any($rounds, static fn (RegistrationRound $round): bool => $round->divisions !== []);

        if ($asks === false) {
            return null;
        }

        if ($divisionId === null || $divisionId === '') {
            return $competition->registrationDivisionQuestion === RegistrationDivisionQuestion::Required
                ? throw new RoundRegistrationRefused(RoundRegistrationRefusal::DivisionMissing)
                : null;
        }

        $division = Uuid::isValid($divisionId) ? $this->entityManager->find(CompetitionDivision::class, $divisionId) : null;

        if ($division === null || $division->competition->id->equals($competition->id) === false) {
            throw new RoundRegistrationRefused(RoundRegistrationRefusal::DivisionUnknown);
        }

        return $division;
    }

    private static function uses(RegistrationRound $round, CompetitionDivision $division): bool
    {
        return array_any($round->divisions, static fn (RoundDivision $used): bool => strtolower($used->id) === $division->id->toString());
    }
}
