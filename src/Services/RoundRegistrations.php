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
    ): RoundChoicePlan {
        $competitionId = $competition->id->toString();
        $rounds = $this->getRegistrationRounds->ofCompetition($competitionId);
        $current = $participant !== null ? $this->getRoundRegistrations->ofParticipant($competitionId, $participant->id->toString()) : [];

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
                ($hasSpot && $round->isFull() === false) || in_array($round->id, $recordedRoundIds, true) ? null : $round->waiting + 1,
            ),
            $wanted,
        );

        $kept = array_filter($current, static fn (RoundRegistrant $registrant): bool => in_array($registrant->roundId, $cancelled, true) === false);

        return new RoundChoicePlan(
            added: $added,
            cancelledRoundIds: $cancelled,
            division: $division,
            holdsAPlace: $recordedRoundIds !== []
                || array_any($kept, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting() === false)
                || array_any($added, static fn (RoundChoicePlacement $placement): bool => $placement->isWaiting() === false),
            waits: array_any($kept, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting())
                || array_any($added, static fn (RoundChoicePlacement $placement): bool => $placement->isWaiting()),
            isPaidAlready: $participant?->registrationStatus === RegistrationStatus::Paid,
        );
    }

    /**
     * Writes the plan on the person's row. The event-level status follows: going with at least one place, on the event's
     * waitlist when the last one was given back and only waits are left - except somebody on the organiser's list, who is
     * going because the organiser says so.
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
            $registration->register($placement->isWaiting(), $division, $now);

            if ($placement->isWaiting() === false) {
                $this->enter($participant, $round, $division);
                $placed[] = $registration;
            }
        }

        $this->takePaymentAlong($participant, $placed, $now);

        if ($plan->placed() !== [] && $participant->registrationStatus === RegistrationStatus::Waitlisted) {
            $participant->promoteFromWaitlist();
        } elseif ($participant->source === ParticipantSource::SelfJoined && $plan->holdsAPlace === false && $plan->waits && $plan->cancelledRoundIds !== []) {
            $participant->waitForAPlace($now);
        }
    }

    /**
     * The place itself - the entry they have in the round already, when there is one. The division goes on a solo entry
     * only: in a pair or team round it is the team's.
     */
    public function enter(CompetitionParticipant $participant, CompetitionRound $round, null|CompetitionDivision $division): void
    {
        $entry = $this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $round->id->toString())
            ?? new CompetitionParticipantRound(Uuid::uuid7(), $participant, $round);

        if ($round->category === RoundCategory::Solo && $division !== null) {
            $entry->changeDivision($division);
        }

        $this->participantRoundRepository->save($entry);
    }

    /**
     * Entries made another way than by the registration - the sheet, a join link, a recorded result, advancing, a check-in
     * at the venue. Every maker of an entry tells it here (RoundEntryMakersTest): the person's wait for the round is over -
     * also one on another row of the same player - they are going, a solo entry gets the division they asked for, and a
     * payment from before they had any round goes to it. Nothing where people do not choose their rounds.
     */
    public function entriesMade(CompetitionParticipantRound ...$entries): void
    {
        $entries = array_values(array_filter($entries, static fn (CompetitionParticipantRound $entry): bool => $entry->round->competition->takesRegistrationsByRound()));

        if ($entries === []) {
            return;
        }

        $waiting = $this->registrationRepository->waitingInRounds(array_map(static fn (CompetitionParticipantRound $entry): CompetitionRound => $entry->round, $entries));
        $now = $this->clock->now();
        /** @var array<string, array{CompetitionParticipant, list<CompetitionRoundRegistration>}> $paid */
        $paid = [];

        foreach ($entries as $entry) {
            $participant = $entry->participant;

            foreach ($waiting as $registration) {
                if ($registration->round->id->equals($entry->round->id) === false) {
                    continue;
                }

                if ($registration->participant->id->equals($participant->id)) {
                    $registration->givePlace();
                    $this->giveAskedDivision($entry, $registration->division);
                } elseif ($participant->player !== null && $registration->participant->isConnectedTo($participant->player)) {
                    $registration->cancel();
                }
            }

            if ($participant->registrationStatus === RegistrationStatus::Waitlisted) {
                $participant->promoteFromWaitlist();
            } elseif ($participant->registrationStatus === RegistrationStatus::Paid) {
                $paid[$participant->id->toString()] ??= [$participant, []];
                $paid[$participant->id->toString()][1][] = $this->registrationRepository->getOrCreate($participant, $entry->round);
            }
        }

        foreach ($paid as [$participant, $registrations]) {
            $this->takePaymentAlong($participant, $registrations, $now);
        }
    }

    /**
     * The event starts asking for rounds: what was noted for the whole event - paid, here - is now said of every round the
     * person is in. Somebody without a round keeps it until they get one. After a time without the choice the event's word
     * is the newer one: a payment or a check-in taken back meanwhile is taken back.
     */
    public function takeOverFromEvent(Competition $competition, DateTimeImmutable $now): void
    {
        foreach ($this->peopleInRounds($competition) as [$participant, $registrations]) {
            if ($participant->registrationStatus === RegistrationStatus::Paid) {
                $this->takePaymentAlong($participant, $registrations, $now);
            } elseif (self::isPaidForAll($registrations)) {
                array_walk($registrations, static fn (CompetitionRoundRegistration $registration) => $registration->unmarkPaid());
            }

            $hereAlready = array_any($registrations, static fn (CompetitionRoundRegistration $registration): bool => $registration->checkedInAt !== null);

            if ($participant->checkedInAt === null) {
                array_walk($registrations, static fn (CompetitionRoundRegistration $registration) => $registration->undoCheckIn());
            } elseif ($hereAlready === false) {
                foreach ($registrations as $registration) {
                    $registration->checkIn($participant->checkedInAt);
                }
            }
        }
    }

    /**
     * ... and stops asking: paid = every round of theirs is, here = checked in for any. What was noted per round stays on
     * the rounds, for when the choice is switched on again.
     */
    public function handBackToEvent(Competition $competition, DateTimeImmutable $now): void
    {
        foreach ($this->peopleInRounds($competition) as [$participant, $registrations]) {
            if (self::isPaidForAll($registrations)) {
                $participant->markPaid(max(array_map(static fn (CompetitionRoundRegistration $registration): DateTimeImmutable => $registration->paidAt ?? $now, $registrations)));
            }

            $checkedIn = array_filter(array_map(static fn (CompetitionRoundRegistration $registration): null|DateTimeImmutable => $registration->checkedInAt, $registrations));

            if ($checkedIn !== []) {
                $participant->checkIn(min($checkedIn));
            } else {
                $participant->undoCheckIn();
            }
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

        foreach ($this->registrationRepository->askedIn($round) as $registration) {
            $participant = $registration->participant;
            $elsewhere = array_diff_key(
                $this->getRoundRegistrations->ofParticipant($round->competition->id->toString(), $participant->id->toString()),
                [$round->id->toString() => true],
            );

            if ($registration->status === RegistrationStatus::Paid) {
                if (array_all($elsewhere, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting())) {
                    $participant->markPaid($registration->paidAt ?? $now);
                }
            } elseif ($elsewhere === [] && $participant->source === ParticipantSource::SelfJoined && $participant->registrationStatus === RegistrationStatus::Waitlisted) {
                $left[] = $participant;
            }
        }

        return $left;
    }

    /**
     * Gives back what the person asked for themselves in rounds still ahead - somebody lets go of a name on the organiser's
     * list, whose own rounds stay the organiser's.
     */
    public function releaseOwnChoices(CompetitionParticipant $participant, DateTimeImmutable $now): void
    {
        $current = $this->getRoundRegistrations->ofParticipant($participant->competition->id->toString(), $participant->id->toString());

        foreach ($this->registrationRepository->ofParticipant($participant) as $roundId => $registration) {
            $mayGo = isset($current[$roundId]) && $current[$roundId]->isFixed === false && $registration->round->isBeforeStartAt($now);

            if ($registration->wasAskedForByThePerson() && $mayGo) {
                $registration->cancel();
                $this->removeEntry($participant, $roundId);
            }
        }
    }

    /**
     * A removed registration comes back (the person registers again): the places it still had were given up with it, also
     * one in a pair or team - the others stay in it. An entry holding a result or an online record stays: it is the
     * organiser's record, and registering for that round again uses it (enter()).
     */
    public function forgetEarlierPlaces(CompetitionParticipant $participant): void
    {
        foreach ($this->registrationRepository->ofParticipant($participant) as $registration) {
            $registration->cancel();
        }

        foreach ($this->participantRoundRepository->ofParticipant($participant->id->toString()) as $entry) {
            $team = $entry->team;

            if ($entry->hasOfficialData() || $team?->hasOfficialData() === true || $this->participantRoundRepository->hasOnlineRecord($entry)) {
                continue;
            }

            if ($team !== null) {
                $team->letGoOfOnlineCaptain($entry);
                $isLast = array_all($this->participantRoundRepository->findByTeam($team), static fn (CompetitionParticipantRound $member): bool => $member === $entry);
                $entry->removeFromTeam();

                if ($isLast) {
                    $this->teamRepository->delete($team);
                }
            }

            $this->participantRoundRepository->delete($entry);
        }

        // Deleted before the new places are written: Doctrine inserts first, and a place is unique per person and round
        $this->entityManager->flush();
    }

    public function round(string $roundId): CompetitionRound
    {
        $round = $this->entityManager->find(CompetitionRound::class, $roundId);
        assert($round !== null);

        return $round;
    }

    /**
     * Paid for the event before they had a round: it is paid for the rounds they get first, all of them
     *
     * @param list<CompetitionRoundRegistration> $registrations
     */
    private function takePaymentAlong(CompetitionParticipant $participant, array $registrations, DateTimeImmutable $now): void
    {
        if ($registrations === [] || $participant->registrationStatus !== RegistrationStatus::Paid) {
            return;
        }

        foreach ($registrations as $registration) {
            $registration->markPaid($participant->paidAt ?? $now);
        }

        $participant->unmarkPaid();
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
     * @return list<array{CompetitionParticipant, non-empty-list<CompetitionRoundRegistration>}> everybody with an entry, and
     *     what is noted of each round of theirs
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

            $people[$participantId] = [$entry->participant, [...$people[$participantId][1] ?? [], $registration]];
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
