<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionDivision;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\RegistrationNotOpen;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Query\CountCompetitionRegistrations;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRegistrationRepository;
use SpeedPuzzling\Web\Results\RegistrationRound;
use SpeedPuzzling\Web\Results\RoundChoicePlacement;
use SpeedPuzzling\Web\Results\RoundChoicePlan;
use SpeedPuzzling\Web\Results\RoundDivision;
use SpeedPuzzling\Web\Results\RoundRegistrant;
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
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param null|CompetitionParticipant $participant null = somebody new, or a removed row that starts fresh
     * @param list<string> $addRoundIds rounds the person has already are left as they are
     * @param list<string> $cancelRoundIds rounds the person does not have are ignored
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

        // Somebody going already holds the event's spot; somebody new waits in every round while the event is full
        $hasSpot = $participant?->isGoing() === true
            || $this->countCompetitionRegistrations->of($competitionId)->isFull($competition->capacity) === false;

        $added = array_map(
            static fn (RegistrationRound $round): RoundChoicePlacement => new RoundChoicePlacement(
                $round,
                $hasSpot && $round->isFull() === false ? null : $round->waiting + 1,
            ),
            $wanted,
        );

        $kept = array_filter($current, static fn (RoundRegistrant $registrant): bool => in_array($registrant->roundId, $cancelled, true) === false);

        return new RoundChoicePlan(
            added: $added,
            cancelledRoundIds: $cancelled,
            division: $division,
            holdsAPlace: array_any($kept, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting() === false)
                || array_any($added, static fn (RoundChoicePlacement $placement): bool => $placement->isWaiting() === false),
            waits: array_any($kept, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting())
                || array_any($added, static fn (RoundChoicePlacement $placement): bool => $placement->isWaiting()),
        );
    }

    /**
     * Writes the plan on the person's row. The event-level status follows: going with at least one place, on the event's
     * waitlist when the last one was given back and only waits are left.
     */
    public function apply(CompetitionParticipant $participant, RoundChoicePlan $plan, DateTimeImmutable $now): void
    {
        $registrations = $this->registrationRepository->ofParticipant($participant);

        foreach ($plan->cancelledRoundIds as $roundId) {
            ($registrations[$roundId] ?? null)?->cancel();
            $this->removeEntry($participant, $roundId);
        }

        foreach ($plan->added as $placement) {
            $round = $this->round($placement->round->id);
            $division = $plan->division !== null && self::uses($placement->round, $plan->division) ? $plan->division : null;
            $this->registrationRepository->getOrCreate($participant, $round)->register($placement->isWaiting(), $division, $now);

            if ($placement->isWaiting() === false) {
                $this->enter($participant, $round, $division);
            }
        }

        if ($plan->placed() !== [] && $participant->registrationStatus === RegistrationStatus::Waitlisted) {
            $participant->promoteFromWaitlist();
        } elseif ($plan->holdsAPlace === false && $plan->waits && $plan->cancelledRoundIds !== []) {
            $participant->waitForAPlace($now);
        }
    }

    /**
     * The place itself. The division goes on a solo entry only - in a pair or team round it is the team's.
     */
    public function enter(CompetitionParticipant $participant, CompetitionRound $round, null|CompetitionDivision $division): void
    {
        $entry = new CompetitionParticipantRound(Uuid::uuid7(), $participant, $round);

        if ($round->category === RoundCategory::Solo) {
            $entry->changeDivision($division);
        }

        $this->participantRoundRepository->save($entry);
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
     * A removed registration comes back (the person registers again): the places it still had were given up with it. An
     * entry holding a result or an online record stays - it is the organiser's record.
     */
    public function forgetEarlierPlaces(CompetitionParticipant $participant): void
    {
        foreach ($this->registrationRepository->ofParticipant($participant) as $registration) {
            $registration->cancel();
        }

        foreach ($this->participantRoundRepository->ofParticipant($participant->id->toString()) as $entry) {
            if ($entry->team === null && $entry->hasOfficialData() === false && $this->participantRoundRepository->hasOnlineRecord($entry) === false) {
                $this->participantRoundRepository->delete($entry);
            }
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
