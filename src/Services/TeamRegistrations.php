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
use SpeedPuzzling\Web\Entity\CompetitionRoundRegistration;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\CompetitionTeamPlace;
use SpeedPuzzling\Web\Entity\CompetitionTeamRegistration;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRegistrationRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamPlaceRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRegistrationRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRepository;
use SpeedPuzzling\Web\Results\RoundPayment;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\TeammateToRegister;
use SpeedPuzzling\Web\Value\TeamToRegister;

/**
 * Pairs and teams registered as a whole by one person (docs/features/competitions-management/registration.md "One person
 * registers the whole pair or team"): what becomes of the team's places, its payment and its captain. The steps themselves -
 * who may, whether there is room, whose turn it is - are RoundRegistrations', which calls this under the event's lock.
 *
 * In a round where people register one by one none of it does anything.
 */
readonly final class TeamRegistrations
{
    public function __construct(
        private CompetitionTeamRegistrationRepository $teamRegistrationRepository,
        private CompetitionTeamPlaceRepository $placeRepository,
        private CompetitionTeamRepository $teamRepository,
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private CompetitionRoundRegistrationRepository $registrationRepository,
        private ParticipantLinks $participantLinks,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * The team waits with its captain: what they wrote down is kept until it has its places
     *
     * @param null|TeamToRegister $team null = as it was written down before
     */
    public function wait(CompetitionParticipant $captain, CompetitionRound $round, null|TeamToRegister $team, DateTimeImmutable $now): void
    {
        if ($round->registersWholeTeams === false) {
            return;
        }

        $registration = $this->registrationOf($captain, $round, $now);

        if ($team !== null) {
            $registration->writeDown($team);
        }
    }

    /**
     * The captain has a place in the round: the team is made around it, with everybody written down. A captain whose place is
     * in a team already came with it from another name of theirs.
     *
     * @return list<CompetitionParticipantRound> the places of the others, for RoundRegistrations::entriesMade()
     */
    public function takePlaces(CompetitionParticipantRound $captainsEntry, null|TeamToRegister $team, null|CompetitionDivision $division, DateTimeImmutable $now): array
    {
        $round = $captainsEntry->round;

        if ($round->registersWholeTeams === false || $captainsEntry->team !== null) {
            return [];
        }

        $captain = $captainsEntry->participant;
        $registration = $this->registrationOf($captain, $round, $now);
        $team ??= $registration->writtenDown();

        $made = new CompetitionTeam(Uuid::uuid7(), $round, $team->name);
        $made->changeDivision($division);
        $this->teamRepository->save($made);
        $captainsEntry->assignToTeam($made);

        $known = $team->teammates !== [] ? $this->peopleOfOtherTeamsOf($captain, $registration) : [];
        $entries = [];

        foreach ($team->teammates as $teammate) {
            $key = mb_strtolower($teammate->name);
            // The same name in a pair and in a team of one captain is one person - but never two places in one round
            $entries[] = $this->putInTheTeam($registration, $made, $teammate, $known[$key] ?? null, $now);
            unset($known[$key]);
        }

        $registration->takesPlacesAs($made);
        // The next round of the same choice finds these people
        $this->entityManager->flush();

        return $entries;
    }

    /**
     * Somebody more on a place of the team that is free
     */
    public function addTeammate(CompetitionTeamRegistration $registration, CompetitionParticipant $captain, TeammateToRegister $teammate, DateTimeImmutable $now): CompetitionParticipantRound
    {
        assert($registration->team !== null);
        $entry = $this->putInTheTeam($registration, $registration->team, $teammate, $this->peopleOfOtherTeamsOf($captain, $registration)[mb_strtolower($teammate->name)] ?? null, $now);
        $this->entityManager->flush();

        return $entry;
    }

    private function putInTheTeam(CompetitionTeamRegistration $registration, CompetitionTeam $team, TeammateToRegister $teammate, null|CompetitionParticipant $known, DateTimeImmutable $now): CompetitionParticipantRound
    {
        $person = $known ?? $this->newPerson($registration->round->competition, $teammate->name, $now);
        $entry = new CompetitionParticipantRound(Uuid::uuid7(), $person, $registration->round, $team);
        $this->participantRoundRepository->save($entry);
        $this->placeRepository->save(new CompetitionTeamPlace(
            Uuid::uuid7(),
            $registration,
            $person,
            // Written down while the team waited, and the account may be gone since: then it is a name like any other
            $teammate->playerId !== null ? $this->entityManager->find(Player::class, $teammate->playerId) : null,
            $teammate->isPicked,
        ));

        return $entry;
    }

    /**
     * Their places in teams are given up - by themselves, by "I'm not playing" or by the captain who wrote them down: each
     * stays its team's. The link they had is dead; whoever came to the event only with a team is not at the event any more.
     *
     * @param list<CompetitionParticipantRound> $entries theirs, deleted already
     */
    public function gone(CompetitionParticipant $person, array $entries, DateTimeImmutable $now): void
    {
        $rounds = array_map(static fn (CompetitionParticipantRound $entry): CompetitionRound => $entry->round, $entries);
        $registrations = $this->registrationRepository->ofParticipants([$person])[$person->id->toString()] ?? [];

        foreach ($registrations as $noted) {
            if ($noted->round !== null && in_array($noted->round, $rounds, true)) {
                $noted->giveBack();
            }
        }

        foreach ($this->placeRepository->ofParticipant($person) as $place) {
            if (in_array($place->registration->round, $rounds, true)) {
                $this->placeRepository->delete($place);
            }
        }

        $this->entityManager->flush();

        if ($this->cameWithATeamOnly($person, $this->participantRoundRepository->ofParticipant($person->id->toString()), $registrations)) {
            $person->softDelete($now);
            $this->participantLinks->participantRemoved($person, $now);
        } elseif ($person->player === null && $person->isDeleted() === false && $person->claimToken !== null) {
            $person->assignClaimToken(OnlineToken::generate());
        }
    }

    /**
     * The organisers changed the names themselves: a captain who wrote one down changes it no more
     *
     * @param list<CompetitionParticipant> $people
     */
    public function namesAreCorrected(array $people, DateTimeImmutable $at): void
    {
        foreach ($this->placeRepository->ofParticipants($people) as $place) {
            $place->nameIsCorrected($at);
        }
    }

    /**
     * Whom captains picked by this account for a place nobody took, with the places they have only that way. A place with an
     * official result is the organisers' record and is left out
     *
     * @return list<array{CompetitionParticipant, list<CompetitionParticipantRound>}>
     */
    public function askedAndNotTaken(Player $player): array
    {
        $asked = [];

        foreach ($this->placeRepository->askedFor($player) as $place) {
            if ($place->participant->player === null) {
                $asked[$place->participant->id->toString()] = $place->participant;
            }
        }

        return array_values(array_map(function (CompetitionParticipant $person): array {
            $entries = [];

            foreach ($this->placeRepository->ofParticipant($person) as $place) {
                $entry = $this->participantRoundRepository->findOfParticipantInRound($person->id->toString(), $place->registration->round->id->toString());

                if ($entry?->team !== null && $entry->team === $place->registration->team && $entry->hasOfficialData() === false && $entry->team->hasOfficialData() === false) {
                    $entries[] = $entry;
                }
            }

            return [$person, $entries];
        }, $asked));
    }

    /** They look after the team from now on */
    public function handOver(CompetitionTeamRegistration $registration, CompetitionParticipant $to): void
    {
        $registration->isLedBy($to);
        // A captain has one team per round
        $this->entityManager->flush();
    }

    /**
     * The captain cancels the whole team: everybody's place is free. Whoever came to the event only with this team, and is
     * in nothing else, is not at the event any more.
     *
     * @return list<CompetitionParticipantRound> the places that are gone, for RoundRegistrations
     */
    public function cancel(CompetitionTeam $team, DateTimeImmutable $now): array
    {
        $registration = $this->teamRegistrationRepository->ofTeam($team);
        $entries = $this->participantRoundRepository->findByTeam($team);
        $people = array_map(static fn (CompetitionParticipantRound $entry): CompetitionParticipant => $entry->participant, $entries);
        $registrations = $this->registrationRepository->ofParticipants($people);

        foreach ($entries as $entry) {
            $person = $entry->participant;

            foreach ($registrations[$person->id->toString()] ?? [] as $noted) {
                if ($noted->round === $team->round) {
                    $noted->giveBack();
                }
            }

            $this->participantRoundRepository->delete($entry);
        }

        if ($registration !== null) {
            $this->teamRegistrationRepository->delete($registration);
        }

        $this->teamRepository->delete($team);
        $this->entityManager->flush();
        $places = $this->participantRoundRepository->ofParticipants($people);

        foreach ($people as $person) {
            $personId = $person->id->toString();

            if ($this->cameWithATeamOnly($person, $places[$personId] ?? [], $registrations[$personId] ?? [])) {
                $person->softDelete($now);
                $this->participantLinks->participantRemoved($person, $now);
            }
        }

        return $entries;
    }

    /**
     * Somebody is not in the team any more, for whatever reason. Their place stays the team's. When it was the captain, whoever
     * took their place first looks after the team from now on, and without anybody like that the organisers do. With the last
     * person the registration ends; what was paid for the team stays with that person, like a payment of their own.
     *
     * @param list<CompetitionParticipantRound> $leaving entries of the team that go - deleted already or not
     * @param bool $losesPayment they were told that the payment goes with it and said yes
     * @param null|CompetitionParticipant $payer the row they go on with, else it is their own
     */
    public function left(CompetitionTeam $team, array $leaving, bool $losesPayment = false, null|CompetitionParticipant $payer = null): void
    {
        $registration = $team->round->registersWholeTeams ? $this->teamRegistrationRepository->ofTeam($team) : null;

        if ($registration === null) {
            return;
        }

        $staying = $this->staying($team, $leaving);

        if ($staying === []) {
            $this->end($registration, $losesPayment ? null : $payer ?? self::payerOf($registration, $leaving));

            return;
        }

        $this->findCaptain($registration, $staying);
    }

    /**
     * Somebody is removed from the event's list. They may come back to their place (the sheet's "Restore"), so a team nobody
     * else is in only rests: it takes no place meanwhile, and its payment is kept like their own
     *
     * @param list<CompetitionParticipantRound> $entries theirs
     */
    public function removed(array $entries): void
    {
        foreach ($entries as $entry) {
            if ($entry->team === null || $entry->round->registersWholeTeams === false) {
                continue;
            }

            $registration = $this->teamRegistrationRepository->ofTeam($entry->team);
            $staying = $this->staying($entry->team, [$entry]);

            if ($registration !== null && $staying !== []) {
                $this->findCaptain($registration, $staying);
            }
        }
    }

    /**
     * @param list<CompetitionParticipantRound> $leaving
     *
     * @return list<CompetitionParticipantRound>
     */
    private function staying(CompetitionTeam $team, array $leaving): array
    {
        return array_values(array_filter(
            $this->participantRoundRepository->findByTeam($team),
            static fn (CompetitionParticipantRound $entry): bool => $entry->team === $team && in_array($entry, $leaving, true) === false && $entry->participant->isGoing(),
        ));
    }

    /**
     * @param non-empty-list<CompetitionParticipantRound> $staying
     */
    private function findCaptain(CompetitionTeamRegistration $registration, array $staying): void
    {
        if ($registration->captain === null || array_any($staying, static fn (CompetitionParticipantRound $entry): bool => $entry->participant === $registration->captain)) {
            return;
        }

        usort($staying, static fn (CompetitionParticipantRound $one, CompetitionParticipantRound $other): int => $one->id->compareTo($other->id));
        // Nobody looks after two in one round: whoever was put into this team while they wait with one of their own is passed over
        $registration->isLedBy(array_find(
            $staying,
            fn (CompetitionParticipantRound $entry): bool => $entry->participant->player !== null && $this->teamRegistrationRepository->ofCaptainInRound($entry->participant, $registration->round) === null,
        )?->participant);
    }

    /**
     * The organisers dissolve the team, or the round goes: what was paid for it is the captain's from now on
     *
     * @param list<CompetitionParticipantRound> $members of the team, for one without a captain
     */
    public function dissolved(CompetitionTeam $team, array $members): void
    {
        $registration = $team->round->registersWholeTeams ? $this->teamRegistrationRepository->ofTeam($team) : null;

        if ($registration !== null) {
            $this->end($registration, self::payerOf($registration, $members));
        }
    }

    /**
     * The round is about to be deleted
     */
    public function roundIsGoing(CompetitionRound $round): void
    {
        foreach ($round->registersWholeTeams ? $this->teamRegistrationRepository->ofRound($round) : [] as $registration) {
            $members = $registration->team !== null ? $this->participantRoundRepository->findByTeam($registration->team) : [];
            $this->end($registration, self::payerOf($registration, $members));
        }

        if ($round->registersWholeTeams) {
            $this->entityManager->flush();
        }
    }

    /**
     * Their account is about to be deleted: the names they wrote down of a team that waits go with it. A team with places goes
     * on without them, whatever becomes of their row on the list - they cannot look after it any more.
     */
    public function accountIsGoing(Player $player): void
    {
        foreach ($this->teamRegistrationRepository->ledBy($player) as $registration) {
            if ($registration->team === null) {
                $this->teamRegistrationRepository->delete($registration);

                continue;
            }

            $staying = $this->staying($registration->team, array_values(array_filter(
                $this->participantRoundRepository->findByTeam($registration->team),
                static fn (CompetitionParticipantRound $entry): bool => $entry->participant === $registration->captain,
            )));

            if ($staying !== []) {
                $this->findCaptain($registration, $staying);
            }
        }
    }

    /**
     * Places captains wrote down that this account took and gives up when it is deleted. One with an official result stays
     *
     * @return list<array{CompetitionParticipant, CompetitionParticipantRound}>
     */
    public function takenBy(Player $player): array
    {
        $taken = [];

        foreach ($this->placeRepository->takenBy($player) as $place) {
            $entry = $this->participantRoundRepository->findOfParticipantInRound($place->participant->id->toString(), $place->registration->round->id->toString());

            if ($entry?->team !== null && $entry->team === $place->registration->team && $entry->hasOfficialData() === false && $entry->team->hasOfficialData() === false) {
                $taken[] = [$place->participant, $entry];
            }
        }

        return $taken;
    }

    /** The round leaves the event with nobody in it: what is left is what somebody wrote down who was removed since */
    public function forgetRound(CompetitionRound $round): void
    {
        foreach ($round->registersWholeTeams ? $this->teamRegistrationRepository->ofRound($round) : [] as $registration) {
            $this->teamRegistrationRepository->delete($registration);
        }
    }

    /** They give their turn in the queue back: the names they wrote down go with it */
    public function turnGivenBack(CompetitionParticipant $captain, null|CompetitionRound $round): void
    {
        $registration = $round?->registersWholeTeams === true ? $this->teamRegistrationRepository->ofCaptainInRound($captain, $round) : null;

        if ($registration !== null && $registration->team === null) {
            $this->teamRegistrationRepository->delete($registration);
        }
    }

    /**
     * Their whole registration ends: whatever they wrote down goes, and the teams they are in go on without them
     *
     * @param list<CompetitionParticipantRound> $entries theirs
     */
    public function leavesTheEvent(CompetitionParticipant $participant, array $entries): void
    {
        $entries = array_filter($entries, static fn (CompetitionParticipantRound $entry): bool => $entry->round->registersWholeTeams && $entry->team !== null);

        foreach ($entries as $entry) {
            assert($entry->team !== null);
            $this->left($entry->team, [$entry], losesPayment: true);
        }

        foreach ($this->teamRegistrationRepository->ofCaptain($participant) as $registration) {
            if ($registration->team === null) {
                $this->teamRegistrationRepository->delete($registration);
            }
        }
    }

    /**
     * The captain goes on with another row: they look after the team, or wait with it, as that one. A team they registered on
     * that row already stays as it is, and is the one that counts.
     *
     * @param bool $withTheirTurn false = only the place changes hands, a team that waits stays where the captain's turn is
     */
    public function goesOnAs(CompetitionParticipant $from, CompetitionParticipant $to, CompetitionRound $round, bool $withTheirTurn = true): void
    {
        $registration = $round->registersWholeTeams ? $this->teamRegistrationRepository->ofCaptainInRound($from, $round) : null;

        if ($registration === null || ($withTheirTurn === false && $registration->team === null)) {
            return;
        }

        if ($this->teamRegistrationRepository->ofCaptainInRound($to, $round) === null) {
            $registration->isLedBy($to);
            // A captain has one team per round: written before anybody else becomes the captain of another
            $this->entityManager->flush();
        } elseif ($registration->team === null) {
            $this->teamRegistrationRepository->delete($registration);
        } else {
            $registration->isLedBy(null);
        }
    }

    /**
     * The team is paid - once, whoever of it the organisers have in front of them
     */
    public function pay(CompetitionTeam $team, DateTimeImmutable $now): void
    {
        $registration = $this->teamRegistrationRepository->ofTeam($team);

        if ($registration === null) {
            // The organisers put it together: nobody more is awaited
            $registration = new CompetitionTeamRegistration(Uuid::uuid7(), $team->round, null, 0, $now);
            $registration->takesPlacesAs($team);
            $this->teamRegistrationRepository->save($registration);
        }

        $registration->pay($now);
    }

    /**
     * @param list<RoundPayment> $payments of teams (RegisteredTeam::$payments) - also one somebody of the team had made before
     *     they were in it
     */
    public function takePaymentsBack(array $payments): void
    {
        foreach ($payments as $payment) {
            if ($payment->isOfTeam) {
                $this->teamRegistrationRepository->find($payment->id)?->takePaymentBack();
            } else {
                $this->entityManager->find(CompetitionRoundRegistration::class, $payment->id)?->takePaymentBack();
            }
        }
    }

    /**
     * Whether nothing but a team brought them to the event, and nothing keeps them there
     *
     * @param list<CompetitionParticipantRound> $places
     * @param list<CompetitionRoundRegistration> $registrations
     */
    public function cameWithATeamOnly(CompetitionParticipant $person, array $places, array $registrations): bool
    {
        return $person->source === ParticipantSource::TeamRegistration
            && $person->isDeleted() === false
            && $person->checkedInAt === null
            && $places === []
            && array_all($registrations, static fn (CompetitionRoundRegistration $noted): bool => $noted->waitingSince === null && $noted->paidAt === null);
    }

    /**
     * Somebody on the list, so that the organisers see the payment - a removed person's is only seen once they come back
     *
     * @param list<CompetitionParticipantRound> $members
     */
    private static function payerOf(CompetitionTeamRegistration $registration, array $members): null|CompetitionParticipant
    {
        if ($registration->captain?->isDeleted() === false) {
            return $registration->captain;
        }

        return array_find($members, static fn (CompetitionParticipantRound $entry): bool => $entry->participant->isDeleted() === false)->participant ?? $registration->captain ?? array_first($members)?->participant;
    }

    private function registrationOf(CompetitionParticipant $captain, CompetitionRound $round, DateTimeImmutable $now): CompetitionTeamRegistration
    {
        $registration = $this->teamRegistrationRepository->ofCaptainInRound($captain, $round);

        if ($registration === null) {
            $places = $round->expectedTeamSize();
            assert($places !== null);
            $registration = new CompetitionTeamRegistration(Uuid::uuid7(), $round, $captain, $places, $now);
            $this->teamRegistrationRepository->save($registration);
        }

        return $registration;
    }

    /**
     * @param null|CompetitionParticipant $payer null = the payment goes with it
     */
    private function end(CompetitionTeamRegistration $registration, null|CompetitionParticipant $payer): void
    {
        if ($registration->paidAt !== null && $payer !== null) {
            $theirs = new PersonsRoundRegistrations($payer, $this->registrationRepository->ofParticipants([$payer])[$payer->id->toString()] ?? [], $this->registrationRepository);

            if ($theirs->find($registration->round->id->toString())?->paidAt === null) {
                $theirs->of($registration->round)->pay($registration->paidAt);
            } else {
                $theirs->payWithoutRound($registration->paidAt);
            }
        }

        $this->teamRegistrationRepository->delete($registration);
        // What is noted of the person is read again by the step that goes on
        $this->entityManager->flush();
    }

    private function newPerson(Competition $competition, string $name, DateTimeImmutable $now): CompetitionParticipant
    {
        $person = new CompetitionParticipant(
            id: Uuid::uuid7(),
            name: $name,
            country: null,
            competition: $competition,
            source: ParticipantSource::TeamRegistration,
        );
        $person->register(RegistrationStatus::Reserved, $now);
        // Their link: the captain sends it, opening a page never makes one
        $person->assignClaimToken(OnlineToken::generate());
        $this->participantRepository->save($person);

        return $person;
    }

    /**
     * Only people these registrations wrote down. Somebody the organisers have on their list is never taken for
     * them by a name alone, also when they put them into the captain's other team: a second person of that name is made, and
     * the organisers see it. The same once somebody took their place: from then on the row is a person's own, and only they
     * can say that they are the other one too.
     *
     * @return array<string, CompetitionParticipant> lower-case name => somebody in another team of the captain, not in this round
     */
    private function peopleOfOtherTeamsOf(CompetitionParticipant $captain, CompetitionTeamRegistration $registration): array
    {
        $people = [];

        foreach ($this->teamRegistrationRepository->ofCaptain($captain) as $other) {
            foreach ($other === $registration || $other->team === null ? [] : $this->placeRepository->ofRegistration($other) as $place) {
                $person = $place->participant;

                if (
                    $person->player === null
                    && $person->isGoing()
                    && $this->participantRoundRepository->findOfParticipantInRound($person->id->toString(), $other->round->id->toString())?->team === $other->team
                    && $this->participantRoundRepository->findOfParticipantInRound($person->id->toString(), $registration->round->id->toString()) === null
                ) {
                    $people[mb_strtolower($person->name)] ??= $person;
                }
            }
        }

        return $people;
    }
}
