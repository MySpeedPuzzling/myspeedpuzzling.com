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
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundDivisionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRegistrationRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRepository;
use SpeedPuzzling\Web\Results\RegistrationRound;
use SpeedPuzzling\Web\Results\RoundChoicePlacement;
use SpeedPuzzling\Web\Results\RoundChoicePlan;
use SpeedPuzzling\Web\Results\RoundDivision;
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
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private CompetitionRoundDivisionRepository $roundDivisionRepository,
        private CompetitionTeamRepository $teamRepository,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param null|CompetitionParticipant $participant null = somebody new, or a removed row that starts fresh
     * @param list<string> $addRoundIds rounds the person has already are left as they are
     * @param list<string> $cancelRoundIds rounds the person does not have are ignored
     * @param list<string> $recordedRoundIds rounds whose entry a removed row kept (CompetitionSelfJoin::roundsKeptByARecord())
     * @param null|CompetitionParticipant $leaving the name on the organiser's list they let go of with it: what they chose
     *     there themselves is given back first (releaseOwnChoices()), so it takes no place and no turn of theirs. A round
     *     they choose again they keep as it was - nobody waiting is passed by that, and they do not pass themselves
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
        bool $releasePaid = false,
        array $recordedRoundIds = [],
        null|CompetitionParticipant $leaving = null,
    ): RoundChoicePlan {
        $competitionId = $competition->id->toString();
        $rounds = $this->getRegistrationRounds->ofCompetition($competitionId);
        $current = $participant !== null ? $this->getRoundRegistrations->ofParticipant($competitionId, $participant->id->toString()) : [];

        $had = $leaving !== null ? $this->ownChoices($leaving, $now) : [];
        $hadPositions = $leaving !== null ? $this->getRoundRegistrations->ofParticipant($competitionId, $leaving->id->toString()) : [];

        foreach ($had as $roundId => $registration) {
            if ($registration->status === RegistrationStatus::Paid && $releasePaid === false) {
                throw new RoundRegistrationRefused(RoundRegistrationRefusal::Paid);
            }

            $rounds[$roundId] = $rounds[$roundId]->withoutOne($hadPositions[$roundId]->isWaiting());
        }

        $cancelled = [];
        foreach (array_unique(array_map(strtolower(...), $cancelRoundIds)) as $roundId) {
            if (isset($current[$roundId]) === false) {
                continue;
            }

            if ($current[$roundId]->isCancellable() === false || $rounds[$roundId]->isAhead === false) {
                throw new RoundRegistrationRefused(RoundRegistrationRefusal::CannotCancel);
            }

            if ($current[$roundId]->isPaid() && $releasePaid === false) {
                throw new RoundRegistrationRefused(RoundRegistrationRefusal::Paid);
            }

            $cancelled[] = $roundId;
        }

        /** @var list<RegistrationRound> $wanted */
        $wanted = [];
        foreach (array_unique(array_map(strtolower(...), $addRoundIds)) as $roundId) {
            if (isset($current[$roundId])) {
                continue;
            }

            $round = $rounds[$roundId] ?? null;

            if ($round === null || $round->isOffered() === false) {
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
        } elseif ($current === []) {
            throw new RoundRegistrationRefused(RoundRegistrationRefusal::NoRound);
        }

        $division = $this->division($competition, $wanted, $divisionId);

        // Somebody going already holds the event's spot; everybody else waits in every round while the event is full
        $hasSpot = $participant?->isGoing() === true
            || $this->countCompetitionRegistrations->of($competitionId)->hasRoomPastTheWaitlist($competition->capacity, 1, $participant !== null ? 1 : 0);

        $added = array_map(
            static fn (RegistrationRound $round): RoundChoicePlacement => new RoundChoicePlacement(
                $round,
                match (true) {
                    in_array($round->id, $recordedRoundIds, true) => null,
                    $hasSpot && isset($had[$round->id]) => $hadPositions[$round->id]->waitlistPosition,
                    $hasSpot && $round->isFull() === false => null,
                    default => $hadPositions[$round->id]->waitlistPosition ?? $round->waiting + 1,
                },
                ($had[$round->id] ?? null)?->registeredAt,
            ),
            $wanted,
        );

        $kept = array_filter($current, static fn (RoundRegistrant $registrant): bool => in_array($registrant->roundId, $cancelled, true) === false);

        $plan = new RoundChoicePlan(
            added: $added,
            cancelledRoundIds: $cancelled,
            division: $division,
            holdsAPlace: $recordedRoundIds !== []
                || array_any($kept, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting() === false)
                || array_any($added, static fn (RoundChoicePlacement $placement): bool => $placement->isWaiting() === false),
            waits: array_any($kept, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting())
                || array_any($added, static fn (RoundChoicePlacement $placement): bool => $placement->isWaiting()),
            isPaidAlready: $participant?->registrationStatus === RegistrationStatus::Paid,
            placesCount: count(array_filter($kept, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting() === false && $rounds[$registrant->roundId]->isAhead))
                + count(array_filter($added, static fn (RoundChoicePlacement $placement): bool => $placement->isWaiting() === false)),
            waitsCount: count(array_filter($kept, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting() && $rounds[$registrant->roundId]->isAhead))
                + count(array_filter($added, static fn (RoundChoicePlacement $placement): bool => $placement->isWaiting())),
        );

        // Paid for the event and no round yet: giving back the last wait would remove a paid registration
        if ($plan->isPaidAlready && $releasePaid === false && $plan->leavesNothing() && $participant?->source === ParticipantSource::SelfJoined) {
            throw new RoundRegistrationRefused(RoundRegistrationRefusal::Paid);
        }

        return $plan;
    }

    /**
     * Writes the plan on the person's row. The event-level status follows: going with at least one place, on the event's
     * waitlist when the last one was given back and only waits are left - except somebody on the organiser's list, who is
     * going because the organiser says so, and somebody who paid for the event.
     */
    public function apply(CompetitionParticipant $participant, RoundChoicePlan $plan, DateTimeImmutable $now): void
    {
        $registrations = $this->registrationRepository->ofParticipant($participant);
        $placed = [];

        foreach ($plan->cancelledRoundIds as $roundId) {
            ($registrations[$roundId] ?? null)?->cancel();
            $this->removeEntry($participant, $roundId);
        }

        foreach ($plan->added as $placement) {
            $round = $this->round($placement->round->id);
            $division = $plan->division !== null && self::uses($placement->round, $plan->division) ? $plan->division : null;
            $registration = $this->registrationRepository->getOrCreate($participant, $round);
            // Paid, but the organiser took them out of the round: asking for it again loses nothing
            $paidAt = $registration->status === RegistrationStatus::Paid ? $registration->paidAt ?? $now : null;
            $registration->register($placement->isWaiting(), $division, $placement->askedAt ?? $now);

            if ($placement->isWaiting() === false) {
                $this->enter($participant, $round, $division);
                $placed[] = $registration;
            }

            if ($paidAt !== null && $placement->isWaiting()) {
                $participant->markPaid($paidAt);
            } elseif ($paidAt !== null) {
                $registration->markPaid($paidAt);
            }
        }

        $this->takePaymentAlong($participant, $placed, $now);

        if ($plan->placed() !== [] && $participant->registrationStatus === RegistrationStatus::Waitlisted) {
            $participant->promoteFromWaitlist();
        } elseif ($participant->registrationStatus !== RegistrationStatus::Paid && $participant->source === ParticipantSource::SelfJoined && $plan->holdsAPlace === false && $plan->waits && $plan->cancelledRoundIds !== []) {
            $participant->waitForAPlace($now);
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
     * The organiser gives them the places they wait for
     *
     * @param list<CompetitionRound> $rounds
     *
     * @return bool they are paid already - with what they paid before they had these rounds
     */
    public function givePlaces(CompetitionParticipant $participant, array $rounds, DateTimeImmutable $now): bool
    {
        $registrations = [];

        foreach ($rounds as $round) {
            $registration = $this->registrationRepository->getOrCreate($participant, $round);
            $registration->givePlace();
            $this->enter($participant, $round, $registration->division);
            $registrations[] = $registration;
        }

        $this->takePaymentAlong($participant, $registrations, $now);

        return $registrations !== [] && self::isPaidForAll($registrations);
    }

    /**
     * Entries made another way than by the registration - the sheet, a join link, a recorded result, advancing, a check-in
     * at the venue. Every maker of an entry tells it here (RoundEntryMakersTest), all of a person's at once: the person's
     * wait for the round is over - also one on another row of the same player - they are going, a solo entry gets the
     * division they asked for, and a payment without a round goes to it. Nothing where people do not choose their rounds.
     */
    public function entriesMade(CompetitionParticipantRound ...$entries): void
    {
        $this->entriesChanged(array_values($entries), [], isSheet: false);
    }

    /**
     * The organiser's sheet makes and removes entries in one go. What was paid for a removed one follows the person to the
     * round they are moved to; left without any round, they are paid for the event until they get one. A wait only rests
     * under an entry of the sheet: a wrong tick taken back leaves them where they waited.
     *
     * @param list<CompetitionParticipantRound> $made
     * @param list<CompetitionParticipantRound> $removed not deleted in the database yet
     */
    public function entriesChanged(array $made, array $removed, bool $isSheet = true): void
    {
        $isByRound = static fn (CompetitionParticipantRound $entry): bool => $entry->round->competition->takesRegistrationsByRound();
        $made = array_values(array_filter($made, $isByRound));
        $removed = array_values(array_filter($removed, static fn (CompetitionParticipantRound $entry): bool => $isByRound($entry) && $entry->participant->isDeleted() === false));

        if ($made === [] && $removed === []) {
            return;
        }

        $now = $this->clock->now();
        $waiting = $made !== [] ? $this->registrationRepository->waitingInRounds(array_map(static fn (CompetitionParticipantRound $entry): CompetitionRound => $entry->round, $made)) : [];
        /** @var array<string, CompetitionParticipant> $people */
        $people = [];
        /** @var array<string, list<CompetitionRound>> $newRounds */
        $newRounds = [];

        foreach ($made as $entry) {
            $participant = $entry->participant;
            $people[$participant->id->toString()] = $participant;
            $newRounds[$participant->id->toString()][] = $entry->round;

            foreach ($waiting as $registration) {
                if ($registration->round->id->equals($entry->round->id) === false) {
                    continue;
                }

                if ($registration->participant->id->equals($participant->id)) {
                    if ($isSheet === false) {
                        $registration->givePlace();
                    }

                    $this->giveAskedDivision($entry, $registration->division);
                } elseif ($participant->player !== null && $registration->participant->isConnectedTo($participant->player)) {
                    $registration->cancel();
                }
            }

            if ($participant->registrationStatus === RegistrationStatus::Waitlisted) {
                $participant->promoteFromWaitlist();
            }
        }

        $withoutPlace = $this->registrationRepository->paidWithoutPlace(array_values($people));

        foreach ($removed as $entry) {
            $registration = $this->registrationRepository->ofParticipant($entry->participant)[$entry->round->id->toString()] ?? null;

            if ($registration?->status === RegistrationStatus::Paid) {
                $people[$entry->participant->id->toString()] = $entry->participant;
                $withoutPlace[$entry->participant->id->toString()][] = $registration;
            }
        }

        foreach ($people as $participantId => $participant) {
            $payments = $withoutPlace[$participantId] ?? [];

            if ($participant->registrationStatus === RegistrationStatus::Paid || $payments !== []) {
                $new = array_map(fn (CompetitionRound $round): CompetitionRoundRegistration => $this->registrationRepository->getOrCreate($participant, $round), $newRounds[$participantId] ?? []);
                $this->takePaymentAlong($participant, $new, $now, $payments);
            }
        }

        foreach ($removed as $entry) {
            $participant = $entry->participant;
            $registrations = $this->registrationRepository->ofParticipant($participant);
            $registration = $registrations[$entry->round->id->toString()] ?? null;
            $left = array_udiff($this->participantRoundRepository->ofParticipant($participant->id->toString()), $removed, static fn (CompetitionParticipantRound $a, CompetitionParticipantRound $b): int => $a->id->compareTo($b->id));

            if ($left !== [] || isset($newRounds[$participant->id->toString()])) {
                continue;
            }

            if ($registration?->status === RegistrationStatus::Paid) {
                $this->keepForTheEvent($participant, $registration, $now);
            } elseif (
                $participant->source === ParticipantSource::SelfJoined
                && $participant->registrationStatus !== RegistrationStatus::Paid
                && array_any($registrations, static fn (CompetitionRoundRegistration $registration): bool => $registration->status === RegistrationStatus::Waitlisted)
            ) {
                $participant->waitForAPlace($participant->registeredAt ?? $now);
            }
        }
    }

    /**
     * The event starts asking for rounds: what was noted for the whole event - paid, here - is now said of every round the
     * person is in. Somebody without a round keeps it until they get one. Whoever is on the event's waitlist but was put
     * into a round for later waits for that round, in the event's order. Nothing is ever taken back by a switch: that is
     * done where the organiser does it (takeBackPaymentOf(), undoCheckInsOf()).
     */
    public function takeOverFromEvent(Competition $competition, DateTimeImmutable $now): void
    {
        foreach ($this->peopleInRounds($competition) as [$participant, $registrations, $entries]) {
            if ($participant->isDeleted()) {
                continue;
            }

            if ($participant->registrationStatus === RegistrationStatus::Waitlisted) {
                $this->waitInsteadOfEntries($participant, $registrations, $entries, $now);

                continue;
            }

            $this->takePaymentAlong($participant, $registrations, $now);

            if ($participant->registrationStatus === RegistrationStatus::Paid) {
                // Every round of theirs says it already
                $participant->unmarkPaid();
            }

            if ($participant->checkedInAt !== null && array_all($registrations, static fn (CompetitionRoundRegistration $registration): bool => $registration->checkedInAt === null)) {
                foreach ($registrations as $registration) {
                    $registration->checkIn($participant->checkedInAt);
                }
            }
        }
    }

    /**
     * ... and stops asking: paid = every round of theirs is, here = checked in for any, or at the event already (the online
     * venue). What was noted per round stays on the rounds, for when the choice is switched on again.
     */
    public function handBackToEvent(Competition $competition, DateTimeImmutable $now): void
    {
        foreach ($this->peopleInRounds($competition) as [$participant, $registrations]) {
            foreach ($registrations as $registration) {
                $registration->givePlace();
            }

            if (self::isPaidForAll($registrations)) {
                $participant->markPaid(self::lastPaidAt($registrations) ?? $now);
            }

            $checkedIn = array_filter(array_map(static fn (CompetitionRoundRegistration $registration): null|DateTimeImmutable => $registration->checkedInAt, $registrations));

            if ($checkedIn !== [] && $participant->checkedInAt === null) {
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
        $paid = array_filter($this->registrationRepository->ofParticipant($participant), static fn (CompetitionRoundRegistration $registration): bool => $registration->status === RegistrationStatus::Paid);

        if ($paid === [] || self::lastPaidAt($paid) != $participant->paidAt) {
            return;
        }

        foreach ($paid as $registration) {
            $registration->unmarkPaid();
        }
    }

    /**
     * "Not here after all" for the whole event - for every round of theirs too, or a switch would say it again
     */
    public function undoCheckInsOf(CompetitionParticipant $participant): void
    {
        foreach ($this->registrationRepository->ofParticipant($participant) as $registration) {
            $registration->undoCheckIn();
        }
    }

    /**
     * The round is about to be deleted, and what people have in it goes with it. Whoever waited only for it, by their own
     * registration, has nothing left at the event: they are returned for the caller to remove. A payment of somebody left
     * without a round is kept as paid for the event - it goes to the next round they get.
     *
     * @return list<CompetitionParticipant>
     */
    public function roundIsGoing(CompetitionRound $round, DateTimeImmutable $now): array
    {
        $left = [];
        $people = $this->getRoundRegistrations->ofCompetition($round->competition->id->toString());

        foreach ($this->registrationRepository->askedIn($round) as $registration) {
            $participant = $registration->participant;
            $isHere = static fn (RoundRegistrant $registrant): bool => $registrant->roundId === $round->id->toString();
            $registrants = $people[$participant->id->toString()] ?? [];
            $here = array_find($registrants, $isHere);
            $elsewhere = array_filter($registrants, static fn (RoundRegistrant $registrant): bool => $isHere($registrant) === false);

            if ($registration->status === RegistrationStatus::Paid) {
                // Without a place in this round either (the organiser took them out of it) nobody was asked about the payment
                if ($here === null || array_all($elsewhere, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting())) {
                    $this->keepForTheEvent($participant, $registration, $now);
                }
            } elseif ($elsewhere === [] && $here?->isOnlyWaiting === true) {
                $left[] = $participant;
            }
        }

        return $left;
    }

    /**
     * Gives back what the person asked for themselves in rounds still ahead - somebody lets go of a name on the organiser's
     * list, whose own rounds stay the organiser's.
     */
    public function releaseOwnChoices(CompetitionParticipant $participant, DateTimeImmutable $now, bool $keepPaid = false): void
    {
        foreach ($this->ownChoices($participant, $now) as $roundId => $registration) {
            if ($keepPaid && $registration->status === RegistrationStatus::Paid) {
                continue;
            }

            $registration->cancel();
            $this->removeEntry($participant, $roundId);
        }
    }

    /**
     * The same person goes on with another row (a partner's invitation, the venue's host): what they chose themselves comes
     * along - the place or the turn in the queue, what they paid. In a round the other row is in already, theirs is over.
     */
    public function moveOwnChoices(CompetitionParticipant $from, CompetitionParticipant $to, DateTimeImmutable $now): void
    {
        $current = $this->getRoundRegistrations->ofParticipant($from->competition->id->toString(), $from->id->toString());

        foreach ($this->ownChoices($from, $now) as $roundId => $registration) {
            $isPlace = $current[$roundId]->isWaiting() === false
                || $this->participantRoundRepository->findOfParticipantInRound($to->id->toString(), $roundId) !== null;
            $division = $registration->division;
            $theirs = $this->registrationRepository->getOrCreate($to, $registration->round);

            if ($isPlace === false && $theirs->status === RegistrationStatus::Paid) {
                // The organiser took this row out of the round it paid for: it waits there now, and the payment stays
                $this->keepForTheEvent($to, $theirs, $now);
            }

            $theirs->takeOver($registration, $isPlace);
            $this->removeEntry($from, $roundId);

            if ($isPlace) {
                $this->enter($to, $registration->round, $division);

                if ($to->registrationStatus === RegistrationStatus::Waitlisted) {
                    $to->promoteFromWaitlist();
                }
            }
        }

        if ($from->source === ParticipantSource::SelfJoined) {
            foreach ($this->registrationRepository->paidWithoutPlace([$from])[$from->id->toString()] ?? [] as $paid) {
                $this->keepForTheEvent($to, $paid, $now);
            }

            if ($from->registrationStatus === RegistrationStatus::Paid) {
                $to->markPaid($from->paidAt ?? $now);
                $from->unmarkPaid();
                $this->takePaymentAlong($to, array_map(
                    fn (CompetitionParticipantRound $entry): CompetitionRoundRegistration => $this->registrationRepository->getOrCreate($to, $entry->round),
                    $this->participantRoundRepository->ofParticipant($to->id->toString()),
                ), $now);
            }
        }

        // Whether the old row is still used is asked of the database next (CompetitionSelfJoin)
        $this->entityManager->flush();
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
        foreach ($this->registrationRepository->ofParticipant($participant) as $registration) {
            $registration->cancel();
        }
    }

    public function round(string $roundId): CompetitionRound
    {
        $round = $this->entityManager->find(CompetitionRound::class, $roundId);
        assert($round !== null);

        return $round;
    }

    /**
     * Paid for the event before they had a round: it is paid for the rounds they get first, all of them. Paid for a round
     * the organiser took them out of: it is paid for the next one, one for one.
     *
     * @param list<CompetitionRoundRegistration> $registrations
     * @param null|list<CompetitionRoundRegistration> $withoutPlace null = read
     */
    private function takePaymentAlong(CompetitionParticipant $participant, array $registrations, DateTimeImmutable $now, null|array $withoutPlace = null): void
    {
        $unpaid = array_filter($registrations, static fn (CompetitionRoundRegistration $registration): bool => $registration->status !== RegistrationStatus::Paid);

        if ($unpaid === []) {
            // Nothing to pay for here - what they paid stays for the next round
            return;
        }

        if ($participant->registrationStatus === RegistrationStatus::Paid) {
            foreach ($unpaid as $registration) {
                $registration->markPaid($participant->paidAt ?? $now);
            }

            $participant->unmarkPaid();

            return;
        }

        $withoutPlace ??= $this->registrationRepository->paidWithoutPlace([$participant])[$participant->id->toString()] ?? [];

        foreach ($withoutPlace as $paid) {
            if (in_array($paid, $registrations, true)) {
                continue;
            }

            $next = array_shift($unpaid);

            if ($next === null) {
                return;
            }

            $next->markPaid($paid->paidAt ?? $now);
            $paid->movePaymentAway();
        }
    }

    /** What they paid for a round that goes away - said of the event until they get another round */
    private function keepForTheEvent(CompetitionParticipant $participant, CompetitionRoundRegistration $registration, DateTimeImmutable $now): void
    {
        $participant->markPaid($registration->paidAt ?? $now);
        $registration->movePaymentAway();
    }

    /**
     * @return array<string, CompetitionRoundRegistration> round id => what the person chose themselves and may give back
     */
    private function ownChoices(CompetitionParticipant $participant, DateTimeImmutable $now): array
    {
        $current = $this->getRoundRegistrations->ofParticipant($participant->competition->id->toString(), $participant->id->toString());

        return array_filter(
            $this->registrationRepository->ofParticipant($participant),
            static fn (CompetitionRoundRegistration $registration, string $roundId): bool => $registration->wasAskedForByThePerson()
                && $registration->status !== null
                && isset($current[$roundId])
                && $current[$roundId]->isFixed === false
                && $registration->round->isBeforeStartAt($now),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * On the event's waitlist, and in rounds "for when they get a spot": they wait for those rounds. With a result or an
     * online record they play already.
     *
     * @param list<CompetitionRoundRegistration> $registrations
     * @param list<CompetitionParticipantRound> $entries the same rounds
     */
    private function waitInsteadOfEntries(CompetitionParticipant $participant, array $registrations, array $entries, DateTimeImmutable $now): void
    {
        if (array_any($entries, $this->isRecord(...))) {
            $participant->promoteFromWaitlist();

            return;
        }

        foreach ($entries as $index => $entry) {
            $registrations[$index]->register(true, $entry->division, $participant->registeredAt ?? $now);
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
            $isLast = array_all($this->participantRoundRepository->findByTeam($team), static fn (CompetitionParticipantRound $member): bool => $member === $entry || $member->team === null);
            $entry->removeFromTeam();

            if ($isLast) {
                $this->teamRepository->delete($team);
            }
        }

        $this->participantRoundRepository->delete($entry);
    }

    /**
     * @param array<CompetitionRoundRegistration> $registrations
     */
    private static function lastPaidAt(array $registrations): null|DateTimeImmutable
    {
        $moments = array_filter(array_map(static fn (CompetitionRoundRegistration $registration): null|DateTimeImmutable => $registration->paidAt, $registrations));

        return $moments !== [] ? max($moments) : null;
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
     * @return list<array{CompetitionParticipant, non-empty-list<CompetitionRoundRegistration>, non-empty-list<CompetitionParticipantRound>}>
     *     everybody with an entry, what is noted of each round of theirs, and the entries in the same order
     */
    private function peopleInRounds(Competition $competition): array
    {
        $registrations = $this->registrationRepository->ofCompetition($competition);
        $people = [];

        foreach ($this->participantRoundRepository->ofCompetition($competition) as $entry) {
            $participantId = $entry->participant->id->toString();
            $registration = $registrations[$participantId][$entry->round->id->toString()] ?? null;

            if ($registration === null) {
                $registration = new CompetitionRoundRegistration(Uuid::uuid7(), $entry->participant, $entry->round);
                $this->registrationRepository->save($registration);
            }

            $people[$participantId] = [
                $entry->participant,
                [...$people[$participantId][1] ?? [], $registration],
                [...$people[$participantId][2] ?? [], $entry],
            ];
        }

        return array_values($people);
    }

    /**
     * @param non-empty-list<CompetitionRoundRegistration> $registrations
     */
    private static function isPaidForAll(array $registrations): bool
    {
        return array_all($registrations, static fn (CompetitionRoundRegistration $registration): bool => $registration->status === RegistrationStatus::Paid);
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
