<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Group;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Entity\SolvingTimePredictionRecord;
use SpeedPuzzling\Web\Query\GetViewerLineUps;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\Insights\GroupLineUpEstimateSource;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\LivePredictionRowsWriter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\SolvingTimePredictor;
use SpeedPuzzling\Web\Value\DifficultySource;
use SpeedPuzzling\Web\Value\LineUp;
use Throwable;

/**
 * The shown prediction of a pair/team result (docs/features/pair-team-predictions/README.md "Storage of the shown
 * pair/team prediction", step 3): when the result is added for today or yesterday (SolvingTimePredictor's rule - a
 * back-dated add gets none, no verdict), the line-up's estimate for the puzzle as the puzzle page showed it right before
 * - the forward path of model v2 (GroupForwardInputs + GroupPredictionModel::predictRow(), mapped by
 * GroupLineUpEstimateSource::estimateOf()), at an event with the model's event offset - is stored as the
 * `group_shown` row of solving_time_prediction, **frozen**: nothing writes it again; only a change of what it was made
 * for (fingerprintOf(): line-up, puzzle, day, first try, unboxed, secret) removes it - the edit handler and the daily
 * run (GroupShownPredictions).
 *
 * Never able to lose the time (the add form must never break): the reads run before persist() in a savepoint, any
 * failure is logged as a warning and the result is saved without a prediction; the row itself is plain values written
 * by LivePredictionRowsWriter's one INSERT after the flush. Nothing to predict with (no v2 fit or its state yet, no
 * member with a pace, a secret puzzle, a block between the members) is silent - production has no v2 state until the
 * daily job's first run. `results_together` is the line-up's printed "N together" (Query\ResultsTogether - the
 * number the puzzle page said, before this result), counted only when there is a prediction to store. Statements:
 * savepoint + the forward path's one (+ the count when it answered) + release; the row joins the post-flush INSERT.
 */
readonly final class GroupShownPredictor
{
    private const string SAVEPOINT = 'group_shown_prediction';
    // The column's length (SolvingTimePredictionRecord::$windowBucket) - the post-flush INSERT must never be refused
    private const int WINDOW_BUCKET_LENGTH = 40;

    public function __construct(
        private GroupForwardInputs $forwardInputs,
        private Connection $connection,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private LivePredictionRowsWriter $liveRows,
        private GetViewerLineUps $getViewerLineUps,
    ) {
    }

    /**
     * Call before persisting a new time (after its team and round are resolved).
     */
    public function predictAddedTime(PuzzleSolvingTime $time): void
    {
        $fingerprint = self::fingerprintOf($time);
        $lineUp = self::lineUpOf($time);

        if (
            $fingerprint === null
            || $lineUp === null
            || $time->player === null
            || $time->secondsToSolve === null
            // The model predicts boxed solves only (GroupResultSet::NOT_PREDICTABLE_UNBOXED)
            || $time->unboxed
            || SolvingTimePredictor::isSolvedRecently($time) === false
        ) {
            return;
        }

        $puzzleId = $time->puzzle->id->toString();
        // A named savepoint, not a nested beginTransaction() (SolvingTimePredictor::reconstructAddedTime() says why);
        // outside a transaction a failed read poisons nothing
        $savepoint = $this->connection->isTransactionActive() ? self::SAVEPOINT : null;

        try {
            if ($savepoint !== null) {
                $this->connection->createSavepoint($savepoint);
            }

            $built = $this->forwardInputs->build($time->player->id->toString(), [$lineUp], [$puzzleId], $this->clock->now());
            // Before persist(): the results together the puzzle page showed, this one not yet among them
            $resultsTogether = $built !== null && $built[1] !== [] && $lineUp->teamId !== null
                ? $this->getViewerLineUps->resultsTogetherOf($lineUp->teamId)
                : 0;

            if ($savepoint !== null) {
                $this->connection->releaseSavepoint($savepoint);
            }

            $record = $built !== null ? $this->record($time, $built, $fingerprint, $resultsTogether) : null;
        } catch (Throwable $e) {
            if ($savepoint !== null) {
                try {
                    $this->connection->rollbackSavepoint($savepoint);
                } catch (Throwable) {
                    // Never created, or released already (the failure came after) - nothing to undo
                }
            }

            $this->logger->warning('Could not predict an added pair/team time - saved without a prediction', [
                'timeId' => $time->id->toString(),
                'exception' => $e,
            ]);

            return;
        }

        if ($record !== null) {
            $this->liveRows->add($record);
        }
    }

    /**
     * What the shown prediction of a pair/team time is made for - GroupPredictionModel::fingerprint() of its current
     * state, exactly as GroupResultSetLoader computes it from the database (solved = COALESCE(finished_at, tracked_at)
     * as the epoch of its wall time, the columns hold no time zone and whole seconds); secret = false, because a secret
     * puzzle never gets one (the daily run sees the puzzle made secret later as a changed fingerprint). Null = solo.
     */
    public static function fingerprintOf(PuzzleSolvingTime $time): null|string
    {
        if ($time->puzzlingTeam === null) {
            return null;
        }

        $solved = $time->finishedAt ?? $time->trackedAt;

        return GroupPredictionModel::fingerprint(
            $time->puzzlingTeam->id->toString(),
            $time->puzzle->id->toString(),
            $time->puzzle->piecesCount,
            (float) new DateTimeImmutable($solved->format('Y-m-d H:i:s'), new DateTimeZone('UTC'))->getTimestamp(),
            $time->firstAttempt,
            $time->unboxed,
            false,
        );
    }

    /**
     * The exact set of people of the time (its pair/team, the tracker included), guests counted, for the forward path
     */
    public static function lineUpOf(PuzzleSolvingTime $time): null|LineUp
    {
        if ($time->puzzlingTeam === null) {
            return null;
        }

        $playerIds = $time->memberPlayerIds();
        $guests = 0;

        foreach ($time->team->puzzlers ?? [] as $puzzler) {
            if ($puzzler->playerId === null) {
                $guests++;
            }
        }

        if (count($playerIds) + $guests < 2) {
            return null;
        }

        return LineUp::create(teamId: $time->puzzlingTeam->id->toString(), playerIds: $playerIds, guestCount: $guests, name: null, members: []);
    }

    /**
     * @param array{0: \SpeedPuzzling\Web\Value\GroupModelParameters, 1: list<array{position: int, puzzleId: string, inputs: GroupRowInputs}>} $built
     */
    private function record(PuzzleSolvingTime $time, array $built, string $fingerprint, int $resultsTogether): null|SolvingTimePredictionRecord
    {
        [$parameters, $rows] = $built;
        $row = $rows[0] ?? null;

        if ($row === null) {
            return null;
        }

        $inputs = $time->isAtEvent() ? $row['inputs']->atEvent() : $row['inputs'];
        $prediction = GroupPredictionModel::predictRow($parameters, $inputs);
        $estimate = GroupLineUpEstimateSource::estimateOf($row['puzzleId'], $prediction, $inputs, $resultsTogether);

        if ($estimate === null) {
            return null;
        }

        $own = $prediction->kind === GroupReplay::KIND_OWN;

        return SolvingTimePredictionRecord::groupShown(
            id: Uuid::uuid7(),
            time: $time,
            modelVersion: $parameters->modelVersion,
            result: new TimePredictionResult(
                predictedSeconds: $estimate->predictedSeconds,
                rangeLowSeconds: $estimate->range50Low,
                rangeHighSeconds: $estimate->range50High,
                difficultyForPlayer: round(exp($prediction->logDifficulty), 6),
                isPersonalized: $own,
                range80LowSeconds: $estimate->range80Low,
                range80HighSeconds: $estimate->range80High,
                difficultySource: DifficultySource::tryFrom($prediction->source),
                // A first try's k (the gate's k buckets, GroupPredictionRowsWriter); a repeat has none
                kIndices: $inputs->first && !$own ? $inputs->k : null,
                priorLog: $inputs->imageLog,
                windowBucket: substr($prediction->bucket, 0, self::WINDOW_BUCKET_LENGTH),
            ),
            // As shown, the gate applied (the estimate's own flag - the model's, or a puzzle without any difficulty: no
            // "likely" range); the model's own verdict stays in the window bucket's rough|firm
            rough: $estimate->rough,
            basis: $estimate->basis,
            resultsTogether: $estimate->resultsTogether,
            fingerprint: $fingerprint,
            computedAt: $this->clock->now(),
        );
    }
}
