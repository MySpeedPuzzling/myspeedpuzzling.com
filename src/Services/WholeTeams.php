<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\CompetitionTeamPlace;
use SpeedPuzzling\Web\Entity\CompetitionTeamRegistration;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\WholeTeamRefused;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Query\SearchPlayers;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRegistrationNamedPuzzlerRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamPlaceRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRegistrationRepository;
use SpeedPuzzling\Web\Value\GuestName;
use SpeedPuzzling\Web\Value\CustomValues;
use SpeedPuzzling\Web\Value\RegistrationNamedPerson;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\TeammateToRegister;
use SpeedPuzzling\Web\Value\TeamToRegister;
use SpeedPuzzling\Web\Value\WholeTeamActor;
use SpeedPuzzling\Web\Value\WholeTeamRefusal;
use SpeedPuzzling\Web\Value\WholeTeamsRead;

/**
 * Who may do what in a pair or team that one person registered (docs/features/competitions-management/registration.md "One
 * person registers the whole pair or team"). Every step of its people asks here first, under the event's participants lock,
 * and nothing is changed before the answer.
 */
readonly final class WholeTeams
{
    public function __construct(
        private TeammateWishAsker $asker,
        private CompetitionTeamRegistrationRepository $teamRegistrationRepository,
        private CompetitionTeamPlaceRepository $placeRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private GetRegistrationRounds $getRegistrationRounds,
        private SearchPlayers $searchPlayers,
        private CompetitionRegistrationNamedPuzzlerRepository $namedPuzzlerRepository,
    ) {
    }

    /**
     * Their own place in a pair or team of the round
     *
     * @return array{CompetitionTeamRegistration, CompetitionParticipantRound}
     *
     * @throws CompetitionNotFound
     * @throws GuestRegistrationNotFound
     * @throws GuestRegistrationRefused
     * @throws WholeTeamRefused
     */
    public function placeOf(WholeTeamActor $actor): array
    {
        foreach ($this->asker->rows($actor->competitionId, $actor->playerId, $actor->guestRegistrationId) as $participant) {
            $entry = $this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $actor->roundId);
            $registration = $entry?->team !== null && $entry->round->registersWholeTeams ? $this->teamRegistrationRepository->ofTeam($entry->team) : null;

            if ($entry !== null && $registration !== null) {
                return [$registration, $entry];
            }
        }

        throw new WholeTeamRefused(WholeTeamRefusal::NotInTeam);
    }

    /**
     * The pair or team of the round they look after
     *
     * @return array{CompetitionTeamRegistration, CompetitionParticipantRound}
     *
     * @throws CompetitionNotFound
     * @throws GuestRegistrationNotFound
     * @throws GuestRegistrationRefused
     * @throws WholeTeamRefused
     */
    public function ledBy(WholeTeamActor $actor): array
    {
        [$registration, $entry] = $this->placeOf($actor);

        if ($registration->captain !== $entry->participant) {
            throw new WholeTeamRefused(WholeTeamRefusal::NotCaptain);
        }

        return [$registration, $entry];
    }

    /**
     * The pair or team they wait with for its places
     *
     * @throws CompetitionNotFound
     * @throws GuestRegistrationNotFound
     * @throws GuestRegistrationRefused
     * @throws WholeTeamRefused
     */
    public function waitingOf(WholeTeamActor $actor): CompetitionTeamRegistration
    {
        foreach ($this->asker->rows($actor->competitionId, $actor->playerId, $actor->guestRegistrationId) as $participant) {
            foreach ($this->teamRegistrationRepository->ofCaptain($participant) as $registration) {
                if ($registration->team === null && $registration->round->id->toString() === $actor->roundId) {
                    return $registration;
                }
            }
        }

        throw new WholeTeamRefused(WholeTeamRefusal::NotInTeam);
    }

    /**
     * Whom the captain wrote down and who has not taken their place yet - never anybody the organisers had on their list
     *
     * @return array{CompetitionTeamPlace, CompetitionParticipantRound}
     *
     * @throws WholeTeamRefused
     */
    public function writtenDown(CompetitionTeamRegistration $registration, string $participantId): array
    {
        foreach ($this->placeRepository->ofRegistration($registration) as $place) {
            $person = $place->participant;

            if ($person->id->toString() !== strtolower($participantId) || $person->isDeleted()) {
                continue;
            }

            $entry = $this->participantRoundRepository->findOfParticipantInRound($person->id->toString(), $registration->round->id->toString());

            if ($entry !== null && $entry->team === $registration->team && self::isOpen($person)) {
                return [$place, $entry];
            }
        }

        throw new WholeTeamRefused(WholeTeamRefusal::NotYours);
    }

    /**
     * Somebody who may look after the pair or team
     *
     * @throws WholeTeamRefused
     */
    public function whoTookTheirPlace(CompetitionTeamRegistration $registration, string $participantId): CompetitionParticipant
    {
        foreach ($registration->team !== null ? $this->participantRoundRepository->findByTeam($registration->team) : [] as $entry) {
            $person = $entry->participant;

            if (
                $person->id->toString() === strtolower($participantId)
                && $person !== $registration->captain
                && $person->isDeleted() === false
                && self::isOpen($person) === false
                // They wait with a team of their own in this round: nobody looks after two
                && $this->teamRegistrationRepository->ofCaptainInRound($person, $registration->round) === null
            ) {
                return $person;
            }
        }

        throw new WholeTeamRefused(WholeTeamRefusal::NobodyToHandTo);
    }

    /**
     * The pairs and teams somebody looks after who is about to leave the event, and who does it from then on: whoever has been in it
     * longest of those who took their place. Where nobody has, the organisers do
     *
     * @return list<array{CompetitionTeamRegistration, CompetitionParticipant}>
     */
    public function nextCaptainsWithout(CompetitionParticipant $captain): array
    {
        $next = [];

        foreach ($this->teamRegistrationRepository->ofCaptain($captain) as $registration) {
            $entries = $registration->team !== null ? $this->participantRoundRepository->findByTeam($registration->team) : [];
            // The ids are made in the order people came
            usort($entries, static fn (CompetitionParticipantRound $one, CompetitionParticipantRound $other): int => $one->id->toString() <=> $other->id->toString());

            foreach ($entries as $entry) {
                try {
                    $next[] = [$registration, $this->whoTookTheirPlace($registration, $entry->participant->id->toString())];

                    break;
                } catch (WholeTeamRefused) {
                    // Not them: their place is not taken, or they look after another one
                }
            }
        }

        return $next;
    }

    /**
     * The places somebody has only because a captain wrote them down, in rounds that are ahead
     *
     * @return list<CompetitionParticipantRound>
     *
     * @throws WholeTeamRefused
     */
    public function placesGivenTo(CompetitionParticipant $person): array
    {
        $entries = [];
        $began = false;

        foreach ($this->placeRepository->ofParticipant($person) as $place) {
            $registration = $place->registration;
            $entry = $this->participantRoundRepository->findOfParticipantInRound($person->id->toString(), $registration->round->id->toString());

            if ($entry === null || $registration->team === null || $entry->team !== $registration->team) {
                continue;
            }

            if ($this->isAhead($registration->round) && self::hasResult($entry) === false) {
                $entries[] = $entry;
            } else {
                $began = true;
            }
        }

        if ($entries === []) {
            throw new WholeTeamRefused($began ? WholeTeamRefusal::Closed : WholeTeamRefusal::NotInTeam);
        }

        return $entries;
    }

    /**
     * @throws WholeTeamRefused
     */
    public function mustBeAhead(CompetitionParticipantRound $entry): void
    {
        if ($this->isAhead($entry->round) === false || self::hasResult($entry)) {
            throw new WholeTeamRefused(WholeTeamRefusal::Closed);
        }
    }

    /**
     * ... and until the last day for changes, like the answers
     *
     * @throws WholeTeamRefused
     */
    public function mustTakeChanges(CompetitionRound $round, null|CompetitionParticipantRound $entry, DateTimeImmutable $now): void
    {
        if ($round->competition->takesChangedRegistrationAnswers($now) === false || $this->isAhead($round) === false || ($entry !== null && self::hasResult($entry))) {
            throw new WholeTeamRefused(WholeTeamRefusal::Closed);
        }
    }

    /**
     * A name the captain writes down. An account stays with it only when it is one they were offered by these words; that it
     * was not is never told.
     *
     * @param null|string $askerId whose account it is - only they pick others from the suggestions
     *
     * @throws WholeTeamRefused
     */
    public function readTeammate(Competition $competition, string $name, null|string $pickedPlayerId, null|string $askerId): TeammateToRegister
    {
        $read = self::readName($name);

        if ($pickedPlayerId === null || $askerId === null) {
            return new TeammateToRegister($read);
        }

        $pickedPlayerId = strtolower($pickedPlayerId);
        $offered = $this->searchPlayers->namesToPick($askerId, [$pickedPlayerId]);
        $isOffered = ($offered[$pickedPlayerId] ?? null) === $name
            && in_array($pickedPlayerId, $this->namedPuzzlerRepository->whoDeclined($competition->id->toString(), $askerId), true) === false;

        return new TeammateToRegister($read, $isOffered ? $pickedPlayerId : null, isPicked: true);
    }

    /**
     * Everybody the form or the page of a waiting team sent, for the places there are beside the captain's. Empty lines are
     * places nobody is known for yet
     *
     * @throws WholeTeamRefused
     */
    public function readTeam(Competition $competition, int $places, TeamToRegister $team, null|string $askerId): TeamToRegister
    {
        if (count($team->teammates) >= $places) {
            throw new WholeTeamRefused(WholeTeamRefusal::NoFreePlace);
        }

        $read = [];

        foreach ($team->teammates as $teammate) {
            $read[] = $one = $this->readTeammate($competition, $teammate->name, $teammate->playerId, $askerId);

            if ($one->playerId !== null && count(array_filter($read, static fn (TeammateToRegister $other): bool => $other->playerId === $one->playerId)) > 1) {
                throw new WholeTeamRefused(WholeTeamRefusal::AlreadyIn);
            }
        }

        return new TeamToRegister(self::readTeamName($team->name), $read);
    }

    /**
     * What a form sent for the rounds somebody registers for, everything that is wrong at once. A round where people register one
     * by one is left out, whatever was sent for it
     *
     * @param list<string> $roundIds
     */
    public function readAll(Competition $competition, array $roundIds, RegistrationOwnAnswers $sent, null|string $askerId): WholeTeamsRead
    {
        $teams = [];
        $refusals = [];

        if ($sent->byQuestion === []) {
            return new WholeTeamsRead();
        }

        $rounds = $this->getRegistrationRounds->ofCompetition($competition->id->toString());

        foreach (array_map(strtolower(...), $roundIds) as $roundId) {
            $places = ($rounds[$roundId] ?? null)?->teamPlaces;

            if ($places === null || $sent->has($roundId) === false) {
                continue;
            }

            try {
                $teams[$roundId] = $this->readTeam($competition, $places, self::sentTeam($sent->to($roundId)), $askerId);
            } catch (WholeTeamRefused $refused) {
                $refusals[$roundId] = $refused->refusal;
            }
        }

        return new WholeTeamsRead($teams, $refusals);
    }

    public static function sentTeam(RegistrationOwnAnswer $sent): TeamToRegister
    {
        return new TeamToRegister($sent->text, array_map(static fn (RegistrationNamedPerson $person): TeammateToRegister => new TeammateToRegister($person->name, $person->playerId), $sent->people));
    }

    /**
     * @return null|string null = no name yet
     *
     * @throws WholeTeamRefused
     */
    public static function readTeamName(null|string $name): null|string
    {
        if (CustomValues::isStorableText($name ?? '', multiline: true) === false) {
            throw new WholeTeamRefused(WholeTeamRefusal::NameInvalid);
        }

        $name = CompetitionTeam::cleanName($name);

        if (mb_strlen($name ?? '') > RegistrationQuestion::TEAM_NAME_MAX_LENGTH) {
            throw new WholeTeamRefused(WholeTeamRefusal::NameTooLong);
        }

        return $name;
    }

    /**
     * @throws WholeTeamRefused
     */
    public static function readName(string $name): string
    {
        return GuestName::read($name) ?? throw new WholeTeamRefused(match (true) {
            trim($name) === '' => WholeTeamRefusal::NameMissing,
            mb_strlen(trim($name)) > GuestName::MAX_LENGTH => WholeTeamRefusal::NameTooLong,
            default => WholeTeamRefusal::NameInvalid,
        });
    }

    /** Nobody took the place: a name the captain still looks after */
    public static function isOpen(CompetitionParticipant $person): bool
    {
        return $person->player === null;
    }

    public function isAhead(CompetitionRound $round): bool
    {
        return ($this->getRegistrationRounds->ofCompetition($round->competition->id->toString())[$round->id->toString()] ?? null)?->isAhead === true;
    }

    private static function hasResult(CompetitionParticipantRound $entry): bool
    {
        return $entry->hasOfficialData() || $entry->team?->hasOfficialData() === true;
    }
}
