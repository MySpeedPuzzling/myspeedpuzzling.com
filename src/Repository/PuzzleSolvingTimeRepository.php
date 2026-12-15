<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Entity\CompetitionSeries;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Entity\PuzzlingTeamMember;
use SpeedPuzzling\Web\Entity\SolvingTimeGrave;
use SpeedPuzzling\Web\Entity\SolvingTimeTombstone;
use SpeedPuzzling\Web\Entity\SolvingTimePredictionRecord;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Value\PredictorKind;
use SpeedPuzzling\Web\Value\PuzzlingType;
use SpeedPuzzling\Web\Value\RemovedResultSnapshot;
use SpeedPuzzling\Web\Value\SolvingTimeDeletedVia;
use SpeedPuzzling\Web\Value\TimePredictionMethod;
use SpeedPuzzling\Web\Value\TimePredictionSource;

readonly final class PuzzleSolvingTimeRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SolvingTimeGraveyardRepository $graveyardRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PuzzleSolvingTimeNotFound
     */
    public function get(string $puzzleSolvingTimeId): PuzzleSolvingTime
    {
        if (!Uuid::isValid($puzzleSolvingTimeId)) {
            throw new PuzzleSolvingTimeNotFound();
        }

        $puzzle = $this->entityManager->find(PuzzleSolvingTime::class, $puzzleSolvingTimeId);

        return $puzzle ?? throw new PuzzleSolvingTimeNotFound();
    }

    /**
     * The result as the database has it now - after PuzzlingTeamMemberConversion changed its people and pair/team in SQL
     * (docs/features/event-results-import/README.md "Claiming a spot"). Call it before changing the entity: a refresh
     * drops whatever was changed on it and not flushed.
     */
    public function reload(PuzzleSolvingTime $solvingTime): void
    {
        $this->entityManager->refresh($solvingTime);
    }

    public function findById(UuidInterface $puzzleSolvingTimeId): null|PuzzleSolvingTime
    {
        return $this->entityManager->find(PuzzleSolvingTime::class, $puzzleSolvingTimeId);
    }

    /**
     * @param list<string> $puzzleSolvingTimeIds
     * @return array<string, PuzzleSolvingTime> keyed by id - the ones that exist
     */
    public function findByIds(array $puzzleSolvingTimeIds): array
    {
        if ($puzzleSolvingTimeIds === []) {
            return [];
        }

        /** @var list<PuzzleSolvingTime> $times */
        $times = $this->entityManager->createQueryBuilder()
            ->select('time')
            ->from(PuzzleSolvingTime::class, 'time')
            ->where('time.id IN (:ids)')
            ->setParameter('ids', $puzzleSolvingTimeIds)
            ->getQuery()
            ->getResult();

        $byId = [];

        foreach ($times as $time) {
            $byId[$time->id->toString()] = $time;
        }

        return $byId;
    }

    /**
     * The listed puzzles' results that carry a finished-puzzle photo of a public player - the photos the image pipeline
     * may analyse (docs/features/insights/finished-photos.md; a private player's photo never leaves the app). One
     * statement.
     *
     * @param list<string> $puzzleIds
     *
     * @return list<PuzzleSolvingTime>
     */
    public function findWithFinishedPhotoOfPuzzles(array $puzzleIds): array
    {
        $puzzleIds = array_values(array_unique(array_map(strtolower(...), array_filter($puzzleIds, Uuid::isValid(...)))));

        if ($puzzleIds === []) {
            return [];
        }

        /** @var list<PuzzleSolvingTime> $times */
        $times = $this->entityManager->createQueryBuilder()
            ->select('time', 'player', 'puzzle')
            ->from(PuzzleSolvingTime::class, 'time')
            ->join('time.player', 'player')
            ->join('time.puzzle', 'puzzle')
            ->where('time.puzzle IN (:puzzleIds)')
            ->andWhere('time.finishedPuzzlePhoto IS NOT NULL')
            // An unfinished result's photo is not of a finished puzzle (unfinished-results-plan.md, step 3)
            ->andWhere('time.piecesPlaced IS NULL')
            ->andWhere('player.isPrivate = false')
            ->setParameter('puzzleIds', $puzzleIds)
            ->getQuery()
            ->getResult();

        return $times;
    }

    /**
     * Results of the pairs/teams with a guest written as several people ("Anna, Ben, Clara") - see SplitCombinedGuests
     *
     * @return list<PuzzleSolvingTime>
     */
    public function findWithCombinedGuest(): array
    {
        /** @var list<PuzzleSolvingTime> $times */
        $times = $this->entityManager->createQueryBuilder()
            ->select('time')
            ->from(PuzzleSolvingTime::class, 'time')
            ->where('time.puzzlingTeam IN (SELECT IDENTITY(guest.team) FROM ' . PuzzlingTeamMember::class . " guest WHERE guest.player IS NULL AND guest.guestName LIKE '%,%')")
            ->orderBy('time.id')
            ->getQuery()
            ->getResult();

        return $times;
    }

    public function save(PuzzleSolvingTime $solvingTime): void
    {
        $this->entityManager->persist($solvingTime);
    }

    /**
     * The one way a solving time is deleted (only account deletion erases times without it): PuzzleSolvingTimeDeleted
     * recalculates statistics and insights; the time is buried whole in the graveyard (disaster recovery, never read)
     * and every registered member gets a tombstone for API clients (docs/features/api/solving-time-sync.md).
     */
    public function delete(PuzzleSolvingTime $solvingTime, SolvingTimeDeletedVia $via): void
    {
        $now = $this->clock->now();

        $this->graveyardRepository->bury(new SolvingTimeGrave(
            id: Uuid::uuid7(),
            solvingTimeId: $solvingTime->id,
            playerId: $solvingTime->player?->id,
            deletedAt: $now,
            deletedVia: $via,
            snapshot: RemovedResultSnapshot::of($solvingTime)->toArray(),
        ));

        foreach ($solvingTime->memberPlayerIds() as $memberPlayerId) {
            $this->graveyardRepository->addTombstone(new SolvingTimeTombstone(
                id: Uuid::uuid7(),
                solvingTimeId: $solvingTime->id,
                playerId: Uuid::fromString($memberPlayerId),
                deletedAt: $now,
            ));
        }

        $this->entityManager->remove($solvingTime);
    }

    /**
     * Solo times with seconds of the player whose prediction was not evaluated yet or (with $withSideRows - once the
     * model is fitted) that have no side-by-side row of the current model version (solving_time_prediction), plus the
     * listed ones - and with $recomputeReconstructed (the time of the current fit) every one whose current model's
     * side-by-side row is a reconstruction computed no later than it (never for the shown prediction - frozen), and $imageTimeIds (first
     * tries waiting for their image / blend rows - GetTimesAwaitingImagePredictions, native SQL the fingerprint needs).
     * Locked for the rest of the transaction: an edit of one of them waits until the new predictions are committed,
     * and two reconstructions of one player never interleave.
     *
     * @param list<string> $alsoTimeIds
     * @param list<string> $imageTimeIds
     * @return list<PuzzleSolvingTime>
     */
    public function findForPredictionOfPlayer(
        string $playerId,
        array $alsoTimeIds = [],
        null|DateTimeImmutable $recomputeReconstructed = null,
        bool $withSideRows = true,
        array $imageTimeIds = [],
        // The candidate model (v4): its row missing (once it is fitted), and with its fit time the reconstructed rows from before it
        bool $withCandidateRows = false,
        null|DateTimeImmutable $recomputeCandidateBefore = null,
        // The candidate's v8 repeat rows (its fit has the v8 repeat model): a repeat - its v7 row personal - without one
        bool $withSkillRepeatRows = false,
        // The candidate's v9 repeat rows (its fit has v9's correction): a repeat - its v7 row personal - without one
        bool $withCorrectedRepeatRows = false,
        // The candidate's v10 repeat rows (its fit has v10's correction): the same way
        bool $withPlayerCorrectedRepeatRows = false,
        // The candidate's v11 repeat rows (its fit has v11's refinement): the same way
        bool $withRefinedRepeatRows = false,
        // v12's rows (it has a fit): a boxed time with what v12 is built on - v7's first try, v11's repeat (OwnRecordSql) -
        // and no row of its own; with a time also the reconstructed ones from before it
        bool $withOwnRecordRows = false,
        null|DateTimeImmutable $recomputeOwnRecordBefore = null,
        // v13's rows (it has a fit): a boxed repeat with v12's and v7's prediction (UsualChangeSql) and no row of its own; with a
        // time also the reconstructed ones from before it
        bool $withUsualChangeRows = false,
        null|DateTimeImmutable $recomputeUsualChangeBefore = null,
    ): array {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('time')
            ->from(PuzzleSolvingTime::class, 'time')
            ->where('time.player = :playerId')
            ->andWhere('time.puzzlingType = :solo')
            ->andWhere('time.secondsToSolve IS NOT NULL')
            ->setParameter('playerId', $playerId)
            ->setParameter('solo', PuzzlingType::Solo);

        // Pending, or without the current model's side-by-side row (solving_time_prediction) once the model is fitted
        $conditions = ['time.predictable IS NULL'];

        if ($withSideRows) {
            $conditions[] = 'NOT EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' record WHERE record.time = time AND record.predictor = :statistical AND record.modelVersion = :modelVersion)';
        }

        if ($alsoTimeIds !== []) {
            $conditions[] = 'time.id IN (:alsoTimeIds)';
            $queryBuilder->setParameter('alsoTimeIds', $alsoTimeIds);
        }

        if ($imageTimeIds !== []) {
            $conditions[] = 'time.id IN (:imageTimeIds)';
            $queryBuilder->setParameter('imageTimeIds', $imageTimeIds);
        }

        if ($withCandidateRows) {
            $conditions[] = 'NOT EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' candidateRecord WHERE candidateRecord.time = time AND candidateRecord.predictor = :candidate AND candidateRecord.modelVersion = :candidateModelVersion)';
            $queryBuilder
                ->setParameter('candidate', PredictorKind::Candidate)
                ->setParameter('candidateModelVersion', CandidatePredictionCalculator::MODEL_VERSION);

            if ($recomputeCandidateBefore !== null) {
                $conditions[] = 'EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' staleCandidate WHERE staleCandidate.time = time AND staleCandidate.predictor = :candidate AND staleCandidate.modelVersion = :candidateModelVersion AND staleCandidate.source = :candidateReconstructed AND staleCandidate.computedAt <= :candidateFittedAt)';
                $queryBuilder
                    ->setParameter('candidateReconstructed', TimePredictionSource::Reconstructed)
                    ->setParameter('candidateFittedAt', $recomputeCandidateBefore);
            }

            if ($withSkillRepeatRows) {
                $conditions[] = 'EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' candidateRepeat WHERE candidateRepeat.time = time AND candidateRepeat.predictor = :candidate AND candidateRepeat.modelVersion = :candidateModelVersion AND candidateRepeat.method = :personal)'
                    . ' AND NOT EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' skillRecord WHERE skillRecord.time = time AND skillRecord.predictor = :candidate AND skillRecord.modelVersion = :skillModelVersion)';
                $queryBuilder
                    ->setParameter('personal', TimePredictionMethod::Personal)
                    ->setParameter('skillModelVersion', CandidatePredictionCalculator::REPEAT_SKILL_VERSION);

                if ($recomputeCandidateBefore !== null) {
                    $conditions[] = 'EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' staleSkill WHERE staleSkill.time = time AND staleSkill.predictor = :candidate AND staleSkill.modelVersion = :skillModelVersion AND staleSkill.source = :candidateReconstructed AND staleSkill.computedAt <= :candidateFittedAt)';
                }
            }

            if ($withCorrectedRepeatRows) {
                $conditions[] = 'EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' correctedCandidateRepeat WHERE correctedCandidateRepeat.time = time AND correctedCandidateRepeat.predictor = :candidate AND correctedCandidateRepeat.modelVersion = :candidateModelVersion AND correctedCandidateRepeat.method = :correctedPersonal)'
                    . ' AND NOT EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' correctedRecord WHERE correctedRecord.time = time AND correctedRecord.predictor = :candidate AND correctedRecord.modelVersion = :correctedModelVersion)';
                $queryBuilder
                    ->setParameter('correctedPersonal', TimePredictionMethod::Personal)
                    ->setParameter('correctedModelVersion', CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION);

                if ($recomputeCandidateBefore !== null) {
                    $conditions[] = 'EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' staleCorrected WHERE staleCorrected.time = time AND staleCorrected.predictor = :candidate AND staleCorrected.modelVersion = :correctedModelVersion AND staleCorrected.source = :candidateReconstructed AND staleCorrected.computedAt <= :candidateFittedAt)';
                }
            }

            if ($withPlayerCorrectedRepeatRows) {
                $conditions[] = 'EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' playerCorrectedCandidateRepeat WHERE playerCorrectedCandidateRepeat.time = time AND playerCorrectedCandidateRepeat.predictor = :candidate AND playerCorrectedCandidateRepeat.modelVersion = :candidateModelVersion AND playerCorrectedCandidateRepeat.method = :playerCorrectedPersonal)'
                    . ' AND NOT EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' playerCorrectedRecord WHERE playerCorrectedRecord.time = time AND playerCorrectedRecord.predictor = :candidate AND playerCorrectedRecord.modelVersion = :playerCorrectedModelVersion)';
                $queryBuilder
                    ->setParameter('playerCorrectedPersonal', TimePredictionMethod::Personal)
                    ->setParameter('playerCorrectedModelVersion', CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION);

                if ($recomputeCandidateBefore !== null) {
                    $conditions[] = 'EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' stalePlayerCorrected WHERE stalePlayerCorrected.time = time AND stalePlayerCorrected.predictor = :candidate AND stalePlayerCorrected.modelVersion = :playerCorrectedModelVersion AND stalePlayerCorrected.source = :candidateReconstructed AND stalePlayerCorrected.computedAt <= :candidateFittedAt)';
                }
            }

            if ($withRefinedRepeatRows) {
                $conditions[] = 'EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' refinedCandidateRepeat WHERE refinedCandidateRepeat.time = time AND refinedCandidateRepeat.predictor = :candidate AND refinedCandidateRepeat.modelVersion = :candidateModelVersion AND refinedCandidateRepeat.method = :refinedPersonal)'
                    . ' AND NOT EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' refinedRecord WHERE refinedRecord.time = time AND refinedRecord.predictor = :candidate AND refinedRecord.modelVersion = :refinedModelVersion)';
                $queryBuilder
                    ->setParameter('refinedPersonal', TimePredictionMethod::Personal)
                    ->setParameter('refinedModelVersion', CandidatePredictionCalculator::REFINED_REPEAT_VERSION);

                if ($recomputeCandidateBefore !== null) {
                    $conditions[] = 'EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' staleRefined WHERE staleRefined.time = time AND staleRefined.predictor = :candidate AND staleRefined.modelVersion = :refinedModelVersion AND staleRefined.source = :candidateReconstructed AND staleRefined.computedAt <= :candidateFittedAt)';
                }
            }

            if ($withOwnRecordRows) {
                $conditions[] = 'time.unboxed = false AND EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' ownRecordBase WHERE ownRecordBase.time = time AND ownRecordBase.predictor = :candidate AND ownRecordBase.predictable = true AND ((ownRecordBase.modelVersion = :candidateModelVersion AND ownRecordBase.method = :ownRecordStatistical) OR (ownRecordBase.modelVersion = :ownRecordRepeatVersion AND ownRecordBase.method = :ownRecordPersonal)))'
                    . ' AND NOT EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' ownRecord WHERE ownRecord.time = time AND ownRecord.predictor = :candidate AND ownRecord.modelVersion = :ownRecordVersion)';
                $queryBuilder
                    ->setParameter('ownRecordStatistical', TimePredictionMethod::Statistical)
                    ->setParameter('ownRecordPersonal', TimePredictionMethod::Personal)
                    ->setParameter('ownRecordRepeatVersion', CandidatePredictionCalculator::REFINED_REPEAT_VERSION)
                    ->setParameter('ownRecordVersion', CandidatePredictionCalculator::OWN_RECORD_VERSION);

                if ($recomputeOwnRecordBefore !== null) {
                    $conditions[] = 'EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' staleOwnRecord WHERE staleOwnRecord.time = time AND staleOwnRecord.predictor = :candidate AND staleOwnRecord.modelVersion = :ownRecordVersion AND staleOwnRecord.source = :ownRecordReconstructed AND staleOwnRecord.computedAt <= :ownRecordFittedAt)';
                    $queryBuilder
                        ->setParameter('ownRecordReconstructed', TimePredictionSource::Reconstructed)
                        ->setParameter('ownRecordFittedAt', $recomputeOwnRecordBefore);
                }
            }

            if ($withUsualChangeRows) {
                $repeatOf = static fn (string $alias, string $version): string => 'EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . " {$alias} WHERE {$alias}.time = time AND {$alias}.predictor = :candidate AND {$alias}.predictable = true AND {$alias}.method = :usualChangePersonal AND {$alias}.predictedSeconds > 0 AND {$alias}.modelVersion = {$version})";
                $conditions[] = 'time.unboxed = false AND ' . $repeatOf('usualChangeOwnRecord', ':usualChangeOwnRecordVersion') . ' AND ' . $repeatOf('usualChangeCandidate', ':candidateModelVersion')
                    . ' AND NOT EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' usualChange WHERE usualChange.time = time AND usualChange.predictor = :candidate AND usualChange.modelVersion = :usualChangeVersion)';
                $queryBuilder
                    ->setParameter('usualChangePersonal', TimePredictionMethod::Personal)
                    ->setParameter('usualChangeOwnRecordVersion', CandidatePredictionCalculator::OWN_RECORD_VERSION)
                    ->setParameter('usualChangeVersion', CandidatePredictionCalculator::USUAL_CHANGE_VERSION);

                if ($recomputeUsualChangeBefore !== null) {
                    $conditions[] = 'EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' staleUsualChange WHERE staleUsualChange.time = time AND staleUsualChange.predictor = :candidate AND staleUsualChange.modelVersion = :usualChangeVersion AND staleUsualChange.source = :usualChangeReconstructed AND staleUsualChange.computedAt <= :usualChangeFittedAt)';
                    $queryBuilder
                        ->setParameter('usualChangeReconstructed', TimePredictionSource::Reconstructed)
                        ->setParameter('usualChangeFittedAt', $recomputeUsualChangeBefore);
                }
            }
        }

        // The current model's reconstructed side-by-side rows again - never the shown prediction (frozen once written,
        // prediction-history.md) and never a live row (history)
        if ($recomputeReconstructed !== null) {
            $conditions[] = 'EXISTS (SELECT 1 FROM ' . SolvingTimePredictionRecord::class . ' reconstructedRecord WHERE reconstructedRecord.time = time AND reconstructedRecord.predictor = :statistical AND reconstructedRecord.modelVersion = :modelVersion AND reconstructedRecord.source = :reconstructed AND reconstructedRecord.computedAt <= :fittedAt)';
            $queryBuilder
                ->setParameter('reconstructed', TimePredictionSource::Reconstructed)
                ->setParameter('fittedAt', $recomputeReconstructed);
        }

        if ($withSideRows || $recomputeReconstructed !== null) {
            $queryBuilder
                ->setParameter('statistical', PredictorKind::Statistical)
                ->setParameter('modelVersion', TimePredictionCalculator::MODEL_VERSION);
        }

        $queryBuilder->andWhere(implode(' OR ', $conditions));

        /** @var list<PuzzleSolvingTime> */
        return $queryBuilder
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getResult();
    }

    /**
     * The unfinished results linked to the round (pieces placed, no time) - they follow its time limit
     * (UnfinishedResultsFollowRoundLimit).
     *
     * @return list<PuzzleSolvingTime>
     */
    public function findUnfinishedOfRound(CompetitionRound $round): array
    {
        /** @var list<PuzzleSolvingTime> $times */
        $times = $this->entityManager->createQueryBuilder()
            ->select('time')
            ->from(PuzzleSolvingTime::class, 'time')
            ->where('time.competitionRound = :round')
            ->andWhere('time.piecesPlaced IS NOT NULL')
            ->andWhere('time.secondsToSolve IS NULL')
            ->setParameter('round', $round->id->toString())
            ->getQuery()
            ->getResult();

        // Still in the database, but already removed in this unit of work (the results import deletes a team gone from
        // the sheet in the same flush that changes the round's limit) - not a result any more
        $unitOfWork = $this->entityManager->getUnitOfWork();

        return array_values(array_filter(
            $times,
            static fn (PuzzleSolvingTime $time): bool => $unitOfWork->isScheduledForDelete($time) === false,
        ));
    }

    /**
     * The times that belong to the round, in its current competition: linked to it (competition_round_id), or - not
     * linked yet - solved in its category on one of its puzzles when this round is their only candidate (no other round
     * of the competition in that category has the puzzle). An unlinked time on a puzzle shared with another round of the
     * category is not this round's to take (SolvingTimeRoundMatch could not place it - it stays with the competition).
     * MoveRoundToCompetition moves them all with the round.
     *
     * Explicit links only: a series pick's edition follows the matching rule, not the round - the reconcile both
     * competitions get after the move re-matches it (docs/features/events-page/high-frequency-series.md P29).
     *
     * @return list<PuzzleSolvingTime>
     */
    public function findByCompetitionRound(CompetitionRound $round): array
    {
        /** @var list<PuzzleSolvingTime> */
        return $this->entityManager->createQueryBuilder()
            ->select('time')
            ->from(PuzzleSolvingTime::class, 'time')
            ->where('time.competition = :competition')
            ->andWhere('time.competitionSeries IS NULL')
            ->andWhere(
                'time.competitionRound = :round OR (time.competitionRound IS NULL AND time.puzzlingType = :category AND time.puzzle IN ('
                . 'SELECT IDENTITY(roundPuzzle.puzzle) FROM ' . CompetitionRoundPuzzle::class . ' roundPuzzle WHERE roundPuzzle.round = :round'
                . ') AND NOT EXISTS ('
                . 'SELECT otherRoundPuzzle.id FROM ' . CompetitionRoundPuzzle::class . ' otherRoundPuzzle JOIN otherRoundPuzzle.round otherRound'
                . ' WHERE otherRound.competition = :competition AND otherRound.category = :roundCategory'
                . ' AND otherRound.id <> :round AND otherRoundPuzzle.puzzle = time.puzzle'
                . '))',
            )
            ->setParameter('competition', $round->competition->id->toString())
            ->setParameter('round', $round->id->toString())
            ->setParameter('category', PuzzlingType::from($round->category->value))
            ->setParameter('roundCategory', $round->category)
            ->orderBy('time.id')
            ->getQuery()
            ->getResult();
    }

    /**
     * The series picks of $series matched to this edition of it - they move with the edition (MoveEventToSeries).
     *
     * @return list<PuzzleSolvingTime>
     */
    public function findSeriesPicksOfEdition(Competition $edition, CompetitionSeries $series): array
    {
        /** @var list<PuzzleSolvingTime> */
        return $this->entityManager->createQueryBuilder()
            ->select('time')
            ->from(PuzzleSolvingTime::class, 'time')
            ->where('time.competition = :edition')
            ->andWhere('time.competitionSeries = :series')
            ->setParameter('edition', $edition->id->toString())
            ->setParameter('series', $series->id->toString())
            ->orderBy('time.id')
            ->getQuery()
            ->getResult();
    }
}
