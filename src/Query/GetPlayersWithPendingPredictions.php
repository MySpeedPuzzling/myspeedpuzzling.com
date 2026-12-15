<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\OwnRecordSql;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChangeSql;

/**
 * Players with at least one solo time with seconds whose prediction was not evaluated yet, or that has no
 * side-by-side row of the current model (solving_time_prediction; once the model is fitted - $withSideRows) - the
 * work list of the prediction backfill; with $recomputeReconstructed (the time of the current fit) also those whose current
 * model's side-by-side row is a reconstruction computed no later than it - so a run that stopped continues where it was.
 * The shown prediction is never listed for a recompute: once written it is frozen (prediction-history.md). Once fitted also the players with a first try still waiting for
 * its image / blend rows (GetTimesAwaitingImagePredictions; with $recomputeImage also the stale ones).
 */
readonly final class GetPlayersWithPendingPredictions
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<string>
     */
    public function all(
        null|DateTimeImmutable $recomputeReconstructed = null,
        bool $withSideRows = true,
        bool $recomputeImage = false,
        // The candidate model (v4): its row missing (once it is fitted), and with a time - its fit - the reconstructed
        // rows from before it
        bool $withCandidateRows = false,
        null|DateTimeImmutable $recomputeCandidateBefore = null,
        // The candidate's v8 repeat rows (its fit has the v8 repeat model): a repeat - its v7 row personal - without one
        bool $withSkillRepeatRows = false,
        // The candidate's v9 repeat rows (its fit has v9's correction): a repeat - its v7 row personal - without one
        bool $withCorrectedRepeatRows = false,
        // The candidate's v10 repeat rows (its fit has v10's correction): a repeat - its v7 row personal - without one
        bool $withPlayerCorrectedRepeatRows = false,
        // The candidate's v11 repeat rows (its fit has v11's refinement): a repeat - its v7 row personal - without one
        bool $withRefinedRepeatRows = false,
        // v12's rows (it has a fit): a boxed time with what v12 is built on (OwnRecordSql) and no row of its own - with a
        // time also the reconstructed ones from before it
        bool $withOwnRecordRows = false,
        null|DateTimeImmutable $recomputeOwnRecordBefore = null,
        // v13's rows (it has a fit): a boxed repeat with v12's and v7's prediction (UsualChangeSql) and no row of its own - with
        // a time also the reconstructed ones from before it
        bool $withUsualChangeRows = false,
        null|DateTimeImmutable $recomputeUsualChangeBefore = null,
    ): array {
        $params = ['modelVersion' => TimePredictionCalculator::MODEL_VERSION];
        $candidate = '';

        if ($withCandidateRows) {
            $candidate = "OR NOT EXISTS (
                SELECT 1 FROM solving_time_prediction c
                WHERE c.time_id = pst.id AND c.predictor = 'candidate' AND c.model_version = :candidateModelVersion
            )";
            $params['candidateModelVersion'] = CandidatePredictionCalculator::MODEL_VERSION;

            if ($recomputeCandidateBefore !== null) {
                $candidate .= " OR EXISTS (
                    SELECT 1 FROM solving_time_prediction c
                    WHERE c.time_id = pst.id AND c.predictor = 'candidate' AND c.model_version = :candidateModelVersion
                        AND c.source = 'reconstructed' AND c.computed_at <= :candidateFittedAt
                )";
                $params['candidateFittedAt'] = $recomputeCandidateBefore->format('Y-m-d H:i:s');
            }

            if ($withSkillRepeatRows) {
                $candidate .= " OR (EXISTS (
                    SELECT 1 FROM solving_time_prediction c
                    WHERE c.time_id = pst.id AND c.predictor = 'candidate' AND c.model_version = :candidateModelVersion AND c.method = 'personal'
                ) AND NOT EXISTS (
                    SELECT 1 FROM solving_time_prediction c
                    WHERE c.time_id = pst.id AND c.predictor = 'candidate' AND c.model_version = :skillModelVersion
                ))";
                $params['skillModelVersion'] = CandidatePredictionCalculator::REPEAT_SKILL_VERSION;

                if ($recomputeCandidateBefore !== null) {
                    $candidate .= " OR EXISTS (
                        SELECT 1 FROM solving_time_prediction c
                        WHERE c.time_id = pst.id AND c.predictor = 'candidate' AND c.model_version = :skillModelVersion
                            AND c.source = 'reconstructed' AND c.computed_at <= :candidateFittedAt
                    )";
                }
            }

            if ($withCorrectedRepeatRows) {
                $candidate .= " OR (EXISTS (
                    SELECT 1 FROM solving_time_prediction c
                    WHERE c.time_id = pst.id AND c.predictor = 'candidate' AND c.model_version = :candidateModelVersion AND c.method = 'personal'
                ) AND NOT EXISTS (
                    SELECT 1 FROM solving_time_prediction c
                    WHERE c.time_id = pst.id AND c.predictor = 'candidate' AND c.model_version = :correctedModelVersion
                ))";
                $params['correctedModelVersion'] = CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION;

                if ($recomputeCandidateBefore !== null) {
                    $candidate .= " OR EXISTS (
                        SELECT 1 FROM solving_time_prediction c
                        WHERE c.time_id = pst.id AND c.predictor = 'candidate' AND c.model_version = :correctedModelVersion
                            AND c.source = 'reconstructed' AND c.computed_at <= :candidateFittedAt
                    )";
                }
            }

            if ($withPlayerCorrectedRepeatRows) {
                $candidate .= " OR (EXISTS (
                    SELECT 1 FROM solving_time_prediction c
                    WHERE c.time_id = pst.id AND c.predictor = 'candidate' AND c.model_version = :candidateModelVersion AND c.method = 'personal'
                ) AND NOT EXISTS (
                    SELECT 1 FROM solving_time_prediction c
                    WHERE c.time_id = pst.id AND c.predictor = 'candidate' AND c.model_version = :playerCorrectedModelVersion
                ))";
                $params['playerCorrectedModelVersion'] = CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION;

                if ($recomputeCandidateBefore !== null) {
                    $candidate .= " OR EXISTS (
                        SELECT 1 FROM solving_time_prediction c
                        WHERE c.time_id = pst.id AND c.predictor = 'candidate' AND c.model_version = :playerCorrectedModelVersion
                            AND c.source = 'reconstructed' AND c.computed_at <= :candidateFittedAt
                    )";
                }
            }

            if ($withRefinedRepeatRows) {
                $candidate .= " OR (EXISTS (
                    SELECT 1 FROM solving_time_prediction c
                    WHERE c.time_id = pst.id AND c.predictor = 'candidate' AND c.model_version = :candidateModelVersion AND c.method = 'personal'
                ) AND NOT EXISTS (
                    SELECT 1 FROM solving_time_prediction c
                    WHERE c.time_id = pst.id AND c.predictor = 'candidate' AND c.model_version = :refinedModelVersion
                ))";
                $params['refinedModelVersion'] = CandidatePredictionCalculator::REFINED_REPEAT_VERSION;

                if ($recomputeCandidateBefore !== null) {
                    $candidate .= " OR EXISTS (
                        SELECT 1 FROM solving_time_prediction c
                        WHERE c.time_id = pst.id AND c.predictor = 'candidate' AND c.model_version = :refinedModelVersion
                            AND c.source = 'reconstructed' AND c.computed_at <= :candidateFittedAt
                    )";
                }
            }

            if ($withOwnRecordRows) {
                $candidate .= " OR (pst.unboxed = false AND EXISTS (
                    SELECT 1 FROM solving_time_prediction c
                    WHERE c.time_id = pst.id AND ((" . OwnRecordSql::isBase('c', false) . ') OR (' . OwnRecordSql::isBase('c', true) . "))
                ) AND NOT EXISTS (
                    SELECT 1 FROM solving_time_prediction c
                    WHERE c.time_id = pst.id AND c.predictor = 'candidate' AND c.model_version = :ownRecordVersion
                ))";
                $params['ownRecordVersion'] = CandidatePredictionCalculator::OWN_RECORD_VERSION;

                if ($recomputeOwnRecordBefore !== null) {
                    $candidate .= " OR EXISTS (
                        SELECT 1 FROM solving_time_prediction c
                        WHERE c.time_id = pst.id AND c.predictor = 'candidate' AND c.model_version = :ownRecordVersion
                            AND c.source = 'reconstructed' AND c.computed_at <= :ownRecordFittedAt
                    )";
                    $params['ownRecordFittedAt'] = $recomputeOwnRecordBefore->format('Y-m-d H:i:s');
                }
            }

            if ($withUsualChangeRows) {
                $candidate .= ' OR (pst.unboxed = false AND EXISTS (
                    SELECT 1 FROM solving_time_prediction c
                    WHERE c.time_id = pst.id AND ' . UsualChangeSql::isRepeatOf('c', CandidatePredictionCalculator::OWN_RECORD_VERSION) . '
                ) AND EXISTS (
                    SELECT 1 FROM solving_time_prediction c
                    WHERE c.time_id = pst.id AND ' . UsualChangeSql::isRepeatOf('c', CandidatePredictionCalculator::MODEL_VERSION) . "
                ) AND NOT EXISTS (
                    SELECT 1 FROM solving_time_prediction c
                    WHERE c.time_id = pst.id AND c.predictor = 'candidate' AND c.model_version = :usualChangeVersion
                ))";
                $params['usualChangeVersion'] = CandidatePredictionCalculator::USUAL_CHANGE_VERSION;

                if ($recomputeUsualChangeBefore !== null) {
                    $candidate .= " OR EXISTS (
                        SELECT 1 FROM solving_time_prediction c
                        WHERE c.time_id = pst.id AND c.predictor = 'candidate' AND c.model_version = :usualChangeVersion
                            AND c.source = 'reconstructed' AND c.computed_at <= :usualChangeFittedAt
                    )";
                    $params['usualChangeFittedAt'] = $recomputeUsualChangeBefore->format('Y-m-d H:i:s');
                }
            }
        }

        $missingSideRow = $withSideRows
            ? "OR NOT EXISTS (
                SELECT 1 FROM solving_time_prediction r
                WHERE r.time_id = pst.id AND r.predictor = 'statistical' AND r.model_version = :modelVersion
            )
            OR " . GetTimesAwaitingImagePredictions::condition($recomputeImage)
            : '';

        if ($withSideRows) {
            $params['now'] = $this->clock->now()->format('Y-m-d H:i:s');
        }

        $reconstructed = '';

        if ($recomputeReconstructed !== null) {
            $reconstructed = "OR EXISTS (
                SELECT 1 FROM solving_time_prediction r
                WHERE r.time_id = pst.id AND r.predictor = 'statistical' AND r.model_version = :modelVersion
                    AND r.source = 'reconstructed' AND r.computed_at <= :fittedAt
            )";
            $params['fittedAt'] = $recomputeReconstructed->format('Y-m-d H:i:s');
        }

        /** @var list<string> */
        return $this->database->fetchFirstColumn("
            SELECT DISTINCT pst.player_id
            FROM puzzle_solving_time pst
            WHERE pst.puzzling_type = 'solo'
                AND pst.player_id IS NOT NULL
                AND pst.seconds_to_solve IS NOT NULL
                AND (
                    pst.predictable IS NULL
                    {$missingSideRow}
                    {$reconstructed}
                    {$candidate}
                )
            ORDER BY pst.player_id
        ", $params);
    }
}
