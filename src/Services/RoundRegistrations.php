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
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Query\CountCompetitionRegistrations;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundDivisionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRegistrationRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRepository;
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
     *
     * @throws RegistrationNotOpen
     * @throws RoundRegistrationRefused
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

        $given = array_diff_key($had, array_flip($addRoundIds));

        $cancelled = [];
        foreach (array_unique(array_map(strtolower(...), $cancelRoundIds)) as $roundId) {
            if (isset($current[$roundId]) === false) {
                continue;
            }

            if ($current[$roundId]->isCancellable() === false || $rounds[$roundId]->isAhead === false) {
                throw new RoundRegistrationRefused(RoundRegistrationRefusal::CannotCancel);
            }

            $given[$roundId] = $current[$roundId];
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
        $hasSpot = $participant?->isGoing() === true
            || $this->countCompetitionRegistrations->of($competitionId)->hasRoomPastTheWaitlist($competition->capacity, 1, $participant !== null ? 1 : 0);

        $added = array_map(
            fn (RegistrationRound $round): RoundChoicePlacement => new RoundChoicePlacement(
                $round,
                match (true) {
                    in_array($round->id, $recordedRoundIds, true) => null,
                    $hasSpot && isset($had[$round->id]) => $had[$round->id]->waitlistPosition,
                    $hasSpot && $round->isFull() === false => null,
                    // The turn they had is kept, so is its number; a place they had becomes the turn they got it with
                    isset($had[$round->id]) => $had[$round->id]->waitlistPosition
                        ?? $this->getRoundRegistrations->positionOf($round->id, $had[$round->id]->registeredAt ?? $now),
                    default => $round->waiting + 1,
                },
                ($had[$round->id] ?? null)?->registeredAt,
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
            ? $mine->payments()
            : self::paymentsOf($given);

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

        $ahead = $this->aheadOfWhatBegan($participant);

        return self::isAgreedTo($ahead !== null ? self::paymentsOf($ahead) : $this->registrationsOf($participant)->payments(), $releasedPayments);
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
        $ahead = $this->aheadOfWhatBegan($participant);

        if ($ahead === null) {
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

            $registrations->find($roundId)?->giveBack();

            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        $this->teammateLeft->leaves($participant, $entries);

        foreach ($entries as $entry) {
            $this->deleteEntry($entry);
        }

        return true;
    }

    /**
     * @return null|array<string, RoundRegistrant> round id => what they have in the rounds still ahead; null: none of the
     *     rounds they have a place in began
     */
    private function aheadOfWhatBegan(CompetitionParticipant $participant): null|array
    {
        if ($participant->competition->registrationManaged === false) {
            return null;
        }

        $competitionId = $participant->competition->id->toString();
        $theirs = $this->getRoundRegistrations->ofParticipant($competitionId, $participant->id->toString());
        $rounds = $this->getRegistrationRounds->ofCompetition($competitionId);

        if (array_all($theirs->places(), static fn (RoundRegistrant $registrant, string $roundId): bool => $rounds[$roundId]->isAhead)) {
            return null;
        }

        return array_filter($theirs->rounds, static fn (string $roundId): bool => $rounds[$roundId]->isAhead, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Writes the plan on the person's row
     */
    public function apply(CompetitionParticipant $participant, RoundChoicePlan $plan, DateTimeImmutable $now): void
    {
        $registrations = $this->registrationsOf($participant);
        $registrations->takePaymentsBack($plan->released);

        foreach ($plan->cancelledRoundIds as $roundId) {
            $registrations->find($roundId)?->giveBack();
            $this->removeEntry($participant, $roundId);
        }

        foreach ($plan->added as $placement) {
            $round = $this->round($placement->round->id);
            $division = $plan->division !== null && self::uses($placement->round, $plan->division) ? $plan->division : null;
            $registrations->of($round)->askFor($placement->isWaiting(), $division, $placement->askedAt ?? $now);

            if ($placement->isWaiting()) {
                // A place that came along from the name they let go of - the full event has none for them
                $this->removeEntry($participant, $placement->round->id);
            } else {
                $this->enter($participant, $round, $division);
            }
        }

        $this->settleTheSpot($participant, $plan->holdsAPlace, $plan->waits, $registrations, $now);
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
    private function enter(CompetitionParticipant $participant, CompetitionRound $round, null|CompetitionDivision $division): void
    {
        $entry = $this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $round->id->toString())
            ?? new CompetitionParticipantRound(Uuid::uuid7(), $participant, $round);

        if ($round->category === RoundCategory::Solo && $division !== null) {
            $entry->changeDivision($division);
        }

        $this->participantRoundRepository->save($entry);
    }

    /**
     * The organiser gives them the places they wait for - the wait is over for good
     *
     * @param list<CompetitionRound> $rounds
     */
    public function givePlaces(CompetitionParticipant $participant, array $rounds): void
    {
        $registrations = $this->registrationsOf($participant);

        foreach ($rounds as $round) {
            $registration = $registrations->of($round);
            $registration->endWait();
            $this->enter($participant, $round, $registration->division);
        }
    }

    /**
     * The organiser notes a payment for each of the rounds
     *
     * @param list<CompetitionRound> $rounds places of theirs nothing pays for
     */
    public function markPaid(CompetitionParticipant $participant, array $rounds, DateTimeImmutable $now): void
    {
        $registrations = $this->registrationsOf($participant);

        foreach ($rounds as $round) {
            $registrations->of($round)->pay($now);
        }
    }

    /**
     * The organiser takes these payments back
     *
     * @param list<RoundPayment> $payments
     */
    public function takePaymentsBack(CompetitionParticipant $participant, PersonsRounds $theirs, array $payments, DateTimeImmutable $now): void
    {
        $registrations = $this->registrationsOf($participant);
        $registrations->takePaymentsBack($payments);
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
     */
    public function entriesChanged(array $made, array $removed): void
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
                    $registration->giveBack();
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
                    ? $registration->giveBack()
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

        $registrations = $this->registrationRepository->ofParticipants(array_values($here));
        $this->forgetRound($round);

        foreach ($here as $participant) {
            $theirs = $people[$participant->id->toString()] ?? new PersonsRounds();
            $isElsewhere = static fn (RoundRegistrant $registrant): bool => $registrant->roundId !== $round->id->toString();
            $isLeftWithNothing = array_any($theirs->rounds, $isElsewhere) === false && $theirs->payments() === [];

            if ($isLeftWithNothing && ($theirs->rounds[$round->id->toString()] ?? null)?->isOnlyWaiting === true) {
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
            static fn (RoundRegistrant $registrant): bool => $withPayments || $registrant->isPaid() === false,
        );
        $registrations = $this->registrationsOf($participant);

        foreach ($theirs->places() as $roundId => $registrant) {
            if (($registrant->isFixed || in_array($roundId, $placesKept, true)) && $registrant->isPaid() === false) {
                $registrations->find($roundId)?->leaveToTheOrganiser();
            }
        }

        // One the organiser noted for another round of the name stays with it
        $registrations->takePaymentsBack(array_values(array_filter(
            self::paymentsOf($own),
            static fn (RoundPayment $payment): bool => $payment->roundId !== null && $registrations->find($payment->roundId)?->registeredAt !== null,
        )));

        foreach (array_keys($own) as $roundId) {
            $registrations->find($roundId)?->giveBack();
            $this->removeEntry($participant, $roundId);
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
                $this->removeEntry($from, $roundId);
                $this->enter($to, $round, $registration->division);
                $hasAPlace = true;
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
     * Their own registration ends and they said yes to losing what they paid with it. The organiser's record says "Paid on …,
     * before the registration was cancelled" (CompetitionParticipant::$paidAt).
     */
    public function endPayments(CompetitionParticipant $participant): void
    {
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
            $registration->giveBack();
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
            $this->deleteEntry($entry);
        }
    }

    /** A result or an online record on it: the organiser's, never deleted by a registration */
    private function isRecord(CompetitionParticipantRound $entry): bool
    {
        return $entry->hasOfficialData() || $entry->team?->hasOfficialData() === true || $this->participantRoundRepository->hasOnlineRecord($entry);
    }

    private function deleteEntry(CompetitionParticipantRound $entry): void
    {
        $team = $entry->team;

        if ($team !== null) {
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

    private function removeEntry(CompetitionParticipant $participant, string $roundId): void
    {
        $entry = $this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $roundId);

        if ($entry !== null) {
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
