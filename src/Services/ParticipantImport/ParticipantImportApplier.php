<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport;

use SpeedPuzzling\Web\Repository\CompetitionTeamWishRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionDivision;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationAnswer;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationQuestion;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\ParticipantImportPreviewStale;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRegistrationQuestionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRepository;
use SpeedPuzzling\Web\Repository\LeagueEntryLinkRepository;
use SpeedPuzzling\Web\Repository\ParticipantLinkRequestRepository;
use SpeedPuzzling\Web\Results\ParticipantImportPlan;
use SpeedPuzzling\Web\Results\ParticipantImportResult;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantImportOperations;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Services\ParticipantLinking\RoundsGoingAlong;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Value\ParticipantLinkAction;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RegistrationStatus;

/**
 * Writes what ParticipantImportPlanner (an import) or SheetChangesPlanner (the participants sheet) planned - through
 * the entities, persist only: the caller's transaction flushes (the handlers; the console façade flushes itself). Ids
 * of new import rows are generated here, never at plan time; the sheet's new rows bring the page's own ids.
 *
 * Every entity the operations reference is loaded before the first change, one statement per kind of entity (`IN`),
 * so a write of 400 people reads as much as a write of one: one that is gone meanwhile (somebody deleted it outside
 * the event's lock) throws ParticipantImportPreviewStale with nothing changed.
 */
readonly final class ParticipantImportApplier
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CompetitionRepository $competitionRepository,
        private CompetitionTeamRepository $competitionTeamRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private ClockInterface $clock,
        private ParticipantLinks $participantLinks,
        private ParticipantLinkRequestRepository $requestRepository,
        private LeagueEntryLinkRepository $leagueEntryLinkRepository,
        private RoundRegistrations $roundRegistrations,
        private CompetitionRegistrationQuestionRepository $questionRepository,
        private RoundsGoingAlong $roundsGoingAlong,
        private CompetitionTeamWishRepository $wishRepository,
    ) {
    }

    /**
     * An import: the people the file names are linked with the method `import` (participant-linking.md §4.1).
     *
     * @throws ParticipantImportPreviewStale
     */
    public function apply(string $competitionId, ParticipantImportPlan $plan): ParticipantImportResult
    {
        $operations = $plan->operations;
        assert($operations instanceof ParticipantImportOperations);

        return $this->applyOperations($competitionId, $operations, ParticipantLinkMethod::Import);
    }

    /**
     * `$linkVia` / `$by`: how the links of these operations are made and by whom (the participants sheet: `organiser`
     * and the organiser who sent the change set) - ParticipantLinks logs them.
     *
     * @throws ParticipantImportPreviewStale
     */
    public function applyOperations(
        string $competitionId,
        ParticipantImportOperations $operations,
        ParticipantLinkMethod $linkVia = ParticipantLinkMethod::Organiser,
        null|Player $by = null,
    ): ParticipantImportResult {
        // The event's pending link requests are read once for every link and removal of these operations
        return $this->participantLinks->inBatch(
            $competitionId,
            fn (): ParticipantImportResult => $this->write($competitionId, $operations, $linkVia, $by),
        );
    }

    /**
     * Rows linked to a player who is not the player any more after these operations. Not a row the player made themselves,
     * unless the player goes on with another one: its rounds are all it has
     *
     * @param array<string, CompetitionParticipant> $existing
     *
     * @return list<CompetitionParticipant>
     */
    private static function losingTheirPlayer(ParticipantImportOperations $operations, array $existing): array
    {
        $connected = array_filter(array_column($operations->participants, 'connectPlayerId'));
        $losing = [];

        foreach ($operations->participants as $operation) {
            $participant = $existing[$operation['key']] ?? null;
            $playerId = $participant?->player?->id->toString();

            if ($participant === null || $playerId === null || $operation['connectPlayerId'] === $playerId) {
                continue;
            }

            if (
                (($operation['disconnect'] ?? false) || $operation['connectPlayerId'] !== null)
                && ($participant->source !== ParticipantSource::SelfJoined || in_array($playerId, $connected, true))
            ) {
                $losing[] = $participant;
            }
        }

        return $losing;
    }

    /**
     * A person who goes on with another row of theirs takes their answers to the organiser's own questions along, as when they
     * change rows themselves (CompetitionSelfJoin). Read before the rows change, for letting go of a player forgets the answers;
     * given after it, so what the row's former person answered is not mistaken for theirs.
     *
     * @param array<string, CompetitionParticipant> $existing
     *
     * @return list<array{from: CompetitionParticipant, to: CompetitionParticipant, answers: array<CompetitionRegistrationAnswer>, there: array<CompetitionRegistrationAnswer>}>
     */
    private static function ownAnswersGoingAlong(ParticipantImportOperations $operations, array $existing): array
    {
        return array_map(
            static fn (array $along): array => [...$along, 'answers' => $along['from']->ownRegistrationAnswers->toArray(), 'there' => $along['to']->ownRegistrationAnswers->toArray()],
            self::goingOnWithAnotherRow($operations, $existing),
        );
    }

    /**
     * @param array<string, CompetitionParticipant> $existing
     *
     * @return list<array{from: CompetitionParticipant, to: CompetitionParticipant}>
     */
    private static function goingOnWithAnotherRow(ParticipantImportOperations $operations, array $existing): array
    {
        $along = [];

        foreach ($operations->participants as $operation) {
            $playerId = $operation['connectPlayerId'];
            $to = $existing[$operation['key']] ?? null;

            if ($to === null || $playerId === null || $to->player?->id->toString() === $playerId) {
                continue;
            }

            foreach ($operations->participants as $other) {
                $before = $existing[$other['key']] ?? null;
                $leaves = $other['softDelete'] || ($other['disconnect'] ?? false) || ($other['connectPlayerId'] !== null && $other['connectPlayerId'] !== $playerId);

                if ($before !== null && $leaves && $before->player?->id->toString() === $playerId) {
                    $along[] = ['from' => $before, 'to' => $to];
                }
            }
        }

        return $along;
    }

    /**
     * The questions these operations answer, and the answers of the people they do it for read at once
     *
     * @return array<string, CompetitionRegistrationQuestion> by id
     *
     * @throws ParticipantImportPreviewStale
     */
    private function questionsAnswered(string $competitionId, ParticipantImportOperations $operations): array
    {
        $answering = array_filter($operations->participants, static fn (array $operation): bool => ($operation['ownAnswers'] ?? []) !== []);

        if ($answering === []) {
            return [];
        }

        $questions = $this->questionRepository->ofCompetition($competitionId);

        foreach ($answering as $operation) {
            if (array_diff_key($operation['ownAnswers'], $questions) !== []) {
                throw new ParticipantImportPreviewStale();
            }
        }

        $this->questionRepository->readAnswersOf(array_values(array_filter(array_column($answering, 'key'), static fn (string $key): bool => str_starts_with($key, 'new:') === false)));

        return $questions;
    }

    /**
     * @throws ParticipantImportPreviewStale
     */
    private function write(
        string $competitionId,
        ParticipantImportOperations $operations,
        ParticipantLinkMethod $linkVia,
        null|Player $by,
    ): ParticipantImportResult {
        $competition = $this->competitionRepository->get($competitionId);
        $now = $this->clock->now();

        // 1. Everything the operations reference - nothing is changed yet

        $participantIds = [];
        $playerIds = [];
        foreach ($operations->participants as $operation) {
            if (!str_starts_with($operation['key'], 'new:')) {
                $participantIds[$operation['key']] = true;
            }
            if ($operation['connectPlayerId'] !== null) {
                $playerIds[$operation['connectPlayerId']] = true;
            }
        }
        foreach ([...$operations->newEntries, ...$operations->addedWishes] as $operation) {
            if (!str_starts_with($operation['participantKey'], 'new:')) {
                $participantIds[$operation['participantKey']] = true;
            }
        }

        $roundIds = [];
        foreach ([...$operations->newTeams, ...$operations->newEntries] as $operation) {
            $roundIds[$operation['roundId']] = true;
        }

        $teamIds = [];
        foreach ([...$operations->newEntries, ...$operations->entryTeams] as $operation) {
            if ($operation['team'] !== null && str_starts_with($operation['team'], 't:')) {
                $teamIds[substr($operation['team'], 2)] = true;
            }
        }
        foreach ($operations->deletedTeams as $teamId) {
            $teamIds[$teamId] = true;
        }
        foreach ($operations->renamedTeams as $operation) {
            $teamIds[$operation['teamId']] = true;
        }

        $entryIds = [];
        foreach ($operations->entryTeams as $operation) {
            $entryIds[$operation['entryId']] = true;
        }
        foreach ($operations->deletedEntries as $entryId) {
            $entryIds[$entryId] = true;
        }
        foreach ($operations->entryDivisions as $operation) {
            if (isset($operation['entryId'])) {
                $entryIds[$operation['entryId']] = true;
            }
        }
        foreach ($operations->teamDivisions as $operation) {
            if (str_starts_with($operation['team'], 't:')) {
                $teamIds[substr($operation['team'], 2)] = true;
            }
        }

        foreach ($operations->movedEntries as $operation) {
            $entryIds[$operation['entryId']] = true;
            $participantIds[$operation['from']] = true;
            $participantIds[$operation['to']] = true;
        }

        $divisionIds = [];
        foreach ([...$operations->entryDivisions, ...$operations->teamDivisions] as $operation) {
            if ($operation['division'] !== null) {
                $divisionIds[$operation['division']] = true;
            }
        }

        $existing = $this->load(CompetitionParticipant::class, array_keys($participantIds), static fn (CompetitionParticipant $participant): string => $participant->id->toString());
        $players = $this->load(Player::class, array_keys($playerIds), static fn (Player $player): string => $player->id->toString());
        $rounds = $this->load(CompetitionRound::class, array_keys($roundIds), static fn (CompetitionRound $round): string => $round->id->toString());
        $teams = $this->load(CompetitionTeam::class, array_keys($teamIds), static fn (CompetitionTeam $team): string => $team->id->toString());
        $entries = $this->load(CompetitionParticipantRound::class, array_keys($entryIds), static fn (CompetitionParticipantRound $entry): string => $entry->id->toString());
        $divisions = $this->load(CompetitionDivision::class, array_keys($divisionIds), static fn (CompetitionDivision $division): string => $division->id->toString());
        $membersOfDeletedTeams = $this->entriesOfTeams($operations->deletedTeams);
        // League overrides of the teams going away (docs/features/leagues/README.md "Who is which team") - kept when the
        // team's people are regrouped into another team, gone with the team otherwise (the foreign key cascades)
        $leagueOverrides = [];
        foreach ($this->leagueEntryLinkRepository->ofTeams($operations->deletedTeams) as $override) {
            $leagueOverrides[$override->team?->id->toString() ?? ''][] = $override;
        }
        // "<league id>|<team object id>" => true: the existing teams these operations may regroup people into that
        // already hold a league's override
        $overrideTaken = [];
        if ($leagueOverrides !== []) {
            foreach ($this->leagueEntryLinkRepository->ofTeams(array_map(strval(...), array_keys($teamIds))) as $override) {
                if ($override->team !== null) {
                    $overrideTaken[$override->league->id->toString() . '|' . spl_object_id($override->team)] = true;
                }
            }
        }
        $declinedRequests = $this->requestRepository->byIds($operations->declinedRequests);
        $wishes = $this->wishRepository->byIds([...$operations->declinedWishes, ...array_column($operations->addedWishes, 'wishId')]);
        $questions = $this->questionsAnswered($competitionId, $operations);

        // 2. The changes

        // Two rows of one person in the round of a pair or team registered as a whole are one place, in the team
        foreach (self::goingOnWithAnotherRow($operations, $existing) as $along) {
            $this->roundRegistrations->goOnInTeamsAs($along['from'], $along['to']);
        }

        // First: what the old row still has decides what is given back with it
        $moved = [];
        foreach ($operations->movedEntries as $operation) {
            $moved[$operation['from'] . '|' . $operation['to']][] = $operation;
        }
        foreach ($moved as $together) {
            $this->roundsGoingAlong->move(
                $existing[$together[0]['from']],
                $existing[$together[0]['to']],
                array_map(static fn (array $operation): CompetitionParticipantRound => $entries[$operation['entryId']], $together),
            );
        }

        /** @var array<string, CompetitionParticipant> $participants key => participant */
        $participants = $existing;
        // Places these operations put into a pair or give a division: the organiser's from now on
        $placesInUse = [];
        foreach ([...$operations->entryTeams, ...$operations->entryDivisions] as $operation) {
            if (isset($operation['entryId'])) {
                $entry = $entries[$operation['entryId']];
                $placesInUse[$entry->participant->id->toString()][] = $entry->round->id->toString();
            }
        }
        $givesUpPaid = array_column(array_filter($operations->participants, static fn (array $operation): bool => $operation['givesUpPaid'] ?? false), 'key', 'key');
        $losing = self::losingTheirPlayer($operations, $existing);
        $this->roundRegistrations->releaseOwnChoicesOf(array_values(array_filter($losing, static fn (CompetitionParticipant $participant): bool => isset($givesUpPaid[$participant->id->toString()]) === false)), placesKept: $placesInUse);
        $this->roundRegistrations->releaseOwnChoicesOf(array_values(array_filter($losing, static fn (CompetitionParticipant $participant): bool => isset($givesUpPaid[$participant->id->toString()]))), withPayments: true, placesKept: $placesInUse);

        $ownAnswers = $competition->registrationHasOwnQuestions ? self::ownAnswersGoingAlong($operations, $existing) : [];

        $namesOfTheOrganisers = [];

        foreach ($operations->participants as $operation) {
            if (str_starts_with($operation['key'], 'new:')) {
                $participant = new CompetitionParticipant(
                    id: isset($operation['id']) ? Uuid::fromString($operation['id']) : Uuid::uuid7(),
                    name: $operation['name'],
                    country: $operation['country'],
                    competition: $competition,
                    source: isset($operation['source']) ? ParticipantSource::from($operation['source']) : ParticipantSource::Imported,
                );

                // The sheet's new rows on an event managing registration hold a spot (registration.md)
                if (($operation['reserve'] ?? false) === true) {
                    $participant->register(RegistrationStatus::Reserved, $now);
                }

                $this->entityManager->persist($participant);
            } else {
                $participant = $existing[$operation['key']];

                // Written down by the captain of a pair or team: from now on the name is the organisers'
                if ($participant->source === ParticipantSource::TeamRegistration && ($participant->name !== $operation['name'] || $operation['markAsImported'])) {
                    $namesOfTheOrganisers[] = $participant;
                }

                if ($participant->name !== $operation['name']) {
                    $participant->updateName($operation['name']);
                }
                if ($participant->country !== $operation['country']) {
                    $participant->updateCountry($operation['country']);
                }
            }

            if ($operation['externalId'] !== $participant->externalId) {
                $participant->updateExternalId($operation['externalId']);
            }

            if (array_key_exists('organizerNote', $operation) && $operation['organizerNote'] !== $participant->organizerNote) {
                $participant->updateOrganizerNote($operation['organizerNote']);
            }

            // The organiser's address of the person (participant-linking.md §7.3) - present = set to it
            if (array_key_exists('email', $operation) && $operation['email'] !== $participant->email) {
                $participant->updateEmail($operation['email']);
            }

            if (array_key_exists('phone', $operation) && $operation['phone'] !== $participant->phone) {
                $participant->updatePhone($operation['phone']);
            }

            // Hidden from the public, or shown again (hidden-names.md) - only the sheet says so, an import leaves it as it is
            if (array_key_exists('nameHidden', $operation)) {
                $operation['nameHidden'] ? $participant->hideName($now) : $participant->showName();
            }

            foreach ($operation['ownAnswers'] ?? [] as $questionId => $answer) {
                $participant->answerOwnQuestion($questions[$questionId], $answer, $now);
            }

            if (($operation['disconnect'] ?? false) === true) {
                // "Not this person" (the sheet's notThem) is a refused pair from now on (participant-linking.md D11)
                $why = ($operation['notThem'] ?? false) === true ? ParticipantLinkAction::NotThisPerson : ParticipantLinkAction::Unlinked;
                $this->participantLinks->unlink($participant, $why, $by, $now);
            }

            // Already linked to the same player (a plan made before the link, re-applied): the link keeps its moment
            // (TimeProposalOwnership)
            if ($operation['connectPlayerId'] !== null) {
                $this->participantLinks->link($participant, $players[$operation['connectPlayerId']], $linkVia, $by, $now);
            }

            if ($operation['markAsImported']) {
                $participant->markAsImported();
            }

            if ($operation['restore']) {
                $participant->restore();

                // No waitlist on an event that does not manage registration (RestoreCompetitionParticipantHandler)
                if (($operation['leaveWaitlist'] ?? false) === true) {
                    $participant->leaveWaitlistOfUnmanagedEvent();
                }
            }

            if ($operation['softDelete']) {
                if (isset($givesUpPaid[$operation['key']])) {
                    $this->roundRegistrations->endPayments($participant);
                }

                $participant->softDelete($now);
                // Its pending link requests are nobody's to decide any more (participant-linking.md §11)
                $this->participantLinks->participantRemoved($participant, $now);
            }

            $participants[$operation['key']] = $participant;
        }

        $this->roundRegistrations->namesAreCorrected($namesOfTheOrganisers, $now);

        foreach ($ownAnswers as $along) {
            $along['to']->takeOwnAnswers($along['answers'], $along['there']);

            // Removed with the link in place: nobody let go of it above
            if ($along['from']->isDeleted()) {
                $along['from']->forgetOwnAnswers();
            }
        }

        /** @var array<string, CompetitionTeam> $newTeams key => team */
        $newTeams = [];
        foreach ($operations->newTeams as $operation) {
            $team = new CompetitionTeam(
                id: isset($operation['id']) ? Uuid::fromString($operation['id']) : Uuid::uuid7(),
                round: $rounds[$operation['roundId']],
                name: $operation['name'],
            );
            $this->competitionTeamRepository->save($team);
            $newTeams[$operation['key']] = $team;
        }

        foreach ($operations->renamedTeams as $operation) {
            $teams[$operation['teamId']]->rename($operation['name']);
        }

        $teamOf = static function (null|string $key) use ($newTeams, $teams): null|CompetitionTeam {
            if ($key === null) {
                return null;
            }

            if (str_starts_with($key, 't:')) {
                return $teams[substr($key, 2)];
            }

            return $newTeams[$key] ?? throw new \LogicException(sprintf('The plan references team "%s" it does not create.', $key));
        };

        /** @var array<string, CompetitionParticipantRound> $createdEntries "<participant key>|<round id>" => entry */
        $createdEntries = [];
        foreach ($operations->newEntries as $operation) {
            $participant = $participants[$operation['participantKey']]
                ?? throw new \LogicException(sprintf('The plan references participant "%s" it does not create.', $operation['participantKey']));

            $entry = new CompetitionParticipantRound(
                id: Uuid::uuid7(),
                participant: $participant,
                round: $rounds[$operation['roundId']],
                team: $teamOf($operation['team']),
            );
            $this->participantRoundRepository->save($entry);
            $createdEntries[$operation['participantKey'] . '|' . $operation['roundId']] = $entry;
        }

        // People choose their rounds: whoever was put into one by hand is going, whoever was taken out may wait again
        $deletedEntries = array_map(static fn (string $entryId): CompetitionParticipantRound => $entries[$entryId], $operations->deletedEntries);
        $this->roundRegistrations->entriesChanged(array_values($createdEntries), $deletedEntries, teamsStay: true);

        // Pairs and teams registered as a whole that somebody leaves - told below, when everybody is where they belong
        $leftTeams = [];
        foreach ([...$deletedEntries, ...array_map(static fn (array $operation): CompetitionParticipantRound => $entries[$operation['entryId']], $operations->entryTeams)] as $entry) {
            if ($entry->team !== null && $entry->round->registersWholeTeams) {
                $leftTeams[$entry->team->id->toString()] = [$entry->team, [...$leftTeams[$entry->team->id->toString()][1] ?? [], $entry]];
            }
        }

        foreach ($operations->entryTeams as $operation) {
            $entry = $entries[$operation['entryId']];
            $team = $teamOf($operation['team']);

            if ($team === null) {
                $entry->removeFromTeam();
            } else {
                $entry->assignToTeam($team);
            }
        }

        foreach ($operations->deletedEntries as $entryId) {
            $this->participantRoundRepository->delete($entries[$entryId]);
        }

        // Divisions (shared-puzzles-and-divisions.md §3) - checked against the round's subset by the planner
        foreach ($operations->entryDivisions as $operation) {
            $entry = isset($operation['entryId'])
                ? $entries[$operation['entryId']]
                : ($createdEntries[($operation['participantKey'] ?? '') . '|' . $operation['roundId']]
                    ?? throw new \LogicException('The plan gives a division to an entry it does not create.'));
            $entry->changeDivision($operation['division'] !== null ? $divisions[$operation['division']] : null);
        }

        foreach ($operations->teamDivisions as $operation) {
            $team = $teamOf($operation['team']);
            assert($team !== null);
            $team->changeDivision($operation['division'] !== null ? $divisions[$operation['division']] : null);
        }

        // Teams deleted - every member let go first, removed people too (they keep their place in the round, WEB-D5)
        foreach ($operations->deletedTeams as $teamId) {
            $team = $teams[$teamId];

            $regroupedInto = [];

            foreach ($membersOfDeletedTeams[$teamId] ?? [] as $entry) {
                // Read from the database: an entry these operations already moved elsewhere is not the team's
                if ($entry->team === $team) {
                    $entry->removeFromTeam();
                } elseif ($entry->team !== null) {
                    $regroupedInto[spl_object_id($entry->team)] = $entry->team;
                }
            }

            // Its people form exactly one other team now: a league override follows them - unless that team has an
            // override of its own in the league (one per team per league), which then stays
            if (count($regroupedInto) === 1) {
                $target = array_values($regroupedInto)[0];

                foreach ($leagueOverrides[$teamId] ?? [] as $override) {
                    $slot = $override->league->id->toString() . '|' . spl_object_id($target);

                    if (isset($overrideTaken[$slot]) === false) {
                        $override->regroupedInto($target);
                        $overrideTaken[$slot] = true;
                    }
                }
            }

            $this->roundRegistrations->teamIsDissolved($team, $membersOfDeletedTeams[$teamId] ?? []);
            unset($leftTeams[$teamId]);
            $this->competitionTeamRepository->delete($team);
        }

        if ($leftTeams !== []) {
            $this->entityManager->flush();
            $this->roundRegistrations->teamsLeft(array_values($leftTeams));
        }

        foreach ($operations->participants as $operation) {
            if ($operation['softDelete']) {
                $this->roundRegistrations->personIsRemoved($participants[$operation['key']]);
            }
        }

        // The organiser's "no" to link requests (the sheet's declineLinkRequest, participant-linking.md §5.3) - a request
        // decided meanwhile is left as it is
        foreach ($declinedRequests as $request) {
            $this->participantLinks->decline($request, $by, $now);
        }

        // ... and to somebody asked for on a free place, or who was put in for them
        foreach ($operations->declinedWishes as $wishId) {
            ($wishes[$wishId] ?? null)?->decline($now);
        }
        foreach ($operations->addedWishes as $operation) {
            ($wishes[$operation['wishId']] ?? null)?->added($participants[$operation['participantKey']]
                ?? throw new \LogicException(sprintf('The plan references participant "%s" it does not create.', $operation['participantKey'])));
        }

        return new ParticipantImportResult(
            added: $operations->added,
            updated: $operations->updated,
            softDeleted: $operations->softDeleted,
            unchanged: $operations->unchanged,
            restored: $operations->restored,
            removed: $operations->removed,
            roundEntriesRemoved: count($operations->deletedEntries),
            teamsRemoved: count($operations->deletedTeams),
        );
    }

    /**
     * One statement for every entity of a kind - all of them, or ParticipantImportPreviewStale.
     *
     * @template T of object
     * @param class-string<T> $class
     * @param list<string> $ids
     * @param callable(T): string $idOf
     * @return array<string, T> id => entity
     *
     * @throws ParticipantImportPreviewStale
     */
    private function load(string $class, array $ids, callable $idOf): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var list<T> $found */
        $found = $this->entityManager->createQueryBuilder()
            ->select('entity')
            ->from($class, 'entity')
            ->where('entity.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        $byId = [];
        foreach ($found as $entity) {
            $byId[$idOf($entity)] = $entity;
        }

        foreach ($ids as $id) {
            if (!isset($byId[strtolower($id)])) {
                throw new ParticipantImportPreviewStale();
            }
        }

        // Keyed the way the operations name them
        $keyed = [];
        foreach ($ids as $id) {
            $keyed[$id] = $byId[strtolower($id)];
        }

        return $keyed;
    }

    /**
     * Every entry still pointing at the given teams, as the database has them - also of removed participants the pages
     * hide (WEB-D5).
     *
     * @param list<string> $teamIds
     * @return array<string, list<CompetitionParticipantRound>> team id => entries
     */
    private function entriesOfTeams(array $teamIds): array
    {
        if ($teamIds === []) {
            return [];
        }

        /** @var list<CompetitionParticipantRound> $found */
        $found = $this->entityManager->createQueryBuilder()
            ->select('entry')
            ->from(CompetitionParticipantRound::class, 'entry')
            ->where('IDENTITY(entry.team) IN (:teamIds)')
            ->setParameter('teamIds', $teamIds)
            ->getQuery()
            ->getResult();

        $byTeam = [];
        foreach ($found as $entry) {
            if ($entry->team !== null) {
                $byTeam[$entry->team->id->toString()][] = $entry;
            }
        }

        $keyed = [];
        foreach ($teamIds as $teamId) {
            $keyed[$teamId] = $byTeam[strtolower($teamId)] ?? [];
        }

        return $keyed;
    }
}
