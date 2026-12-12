<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\LineUpEstimate;
use SpeedPuzzling\Web\Services\Insights\GroupLineUpEstimateSource;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupReplay;
use SpeedPuzzling\Web\Value\LineUpEstimateBasis;
use SpeedPuzzling\Web\Value\PredictorKind;
use SpeedPuzzling\Web\Value\TimePredictionMethod;

/**
 * What was predicted for a pair/team result - its frozen `group_shown` row (GroupShownPredictor,
 * docs/features/pair-team-predictions/README.md "Storage of the shown pair/team prediction") as the estimate it was,
 * "rough" with the gate applied at display (GroupLineUpEstimateSource::shownRough(): the model's flag, or a puzzle
 * without any difficulty). One statement on solving_time_prediction alone; no other player's identity is read - the
 * caller decides who may see it (the recap: AddedTimeRecapController, the API POST: the token owner's own result).
 */
readonly final class GetGroupShownPrediction
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function ofTime(string $timeId, string $puzzleId): null|LineUpEstimate
    {
        /** @var false|array{predicted_seconds: int|string, range50_low: int|string, range50_high: int|string, range80_low: null|int|string, range80_high: null|int|string, rough: null|bool, basis: null|string, results_together: null|int|string, difficulty_source: null|string, method: null|string} $row */
        $row = $this->connection->fetchAssociative(
            'SELECT predicted_seconds, range50_low, range50_high, range80_low, range80_high, rough, basis, results_together, difficulty_source, method
            FROM solving_time_prediction
            WHERE time_id = :timeId
                AND predictor = :predictor
                AND predictable = true
                AND predicted_seconds IS NOT NULL
                AND range50_low IS NOT NULL
                AND range50_high IS NOT NULL
            ORDER BY model_version DESC
            LIMIT 1',
            ['timeId' => $timeId, 'predictor' => PredictorKind::GroupShown->value],
        );

        if ($row === false) {
            return null;
        }

        $predicted = (int) $row['predicted_seconds'];
        $own = $row['method'] === TimePredictionMethod::Personal->value;

        return new LineUpEstimate(
            puzzleId: $puzzleId,
            predictedSeconds: $predicted,
            range50Low: (int) $row['range50_low'],
            range50High: (int) $row['range50_high'],
            range80Low: $row['range80_low'] !== null ? (int) $row['range80_low'] : (int) $row['range50_low'],
            range80High: $row['range80_high'] !== null ? (int) $row['range80_high'] : (int) $row['range50_high'],
            rough: GroupLineUpEstimateSource::shownRough(
                $row['rough'],
                $row['difficulty_source'] ?? 'none',
                $own ? GroupReplay::KIND_OWN : GroupReplay::KIND_FIRST,
            ),
            basis: $row['basis'] !== null ? (LineUpEstimateBasis::tryFrom($row['basis']) ?? LineUpEstimateBasis::Members) : ($own ? LineUpEstimateBasis::OwnTime : LineUpEstimateBasis::Members),
            resultsTogether: (int) ($row['results_together'] ?? 0),
        );
    }
}
