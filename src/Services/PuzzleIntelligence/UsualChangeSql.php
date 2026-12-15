<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Value\PredictorKind;
use SpeedPuzzling\Web\Value\TimePredictionMethod;

/**
 * Which stored rows v13 rests on (README "Candidate v13") - the one definition for the daily fit, the live readers and the
 * reconstruction: every time that counts as a result (OwnRecordSql::countsAsResult()) with v12's and v7's predictable
 * prediction of it as a repeat (null for a first try). The shown prediction is never read.
 */
final class UsualChangeSql
{
    /**
     * The side-by-side row $rowAlias as a repeat's prediction of v12 / of v7 ($version)
     */
    public static function isRepeatOf(string $rowAlias, int $version): string
    {
        return sprintf(
            "%1\$s.predictor = '%2\$s' AND %1\$s.model_version = %3\$d AND %1\$s.predictable = true AND %1\$s.method = '%4\$s' AND %1\$s.predicted_seconds > 0",
            $rowAlias,
            PredictorKind::Candidate->value,
            $version,
            TimePredictionMethod::Personal->value,
        );
    }

    /**
     * LEFT JOINs of v12's (own_row) and v7's (first_row) repeat prediction of the time
     */
    public static function predictionJoins(string $timeAlias): string
    {
        return "LEFT JOIN solving_time_prediction own_row ON own_row.time_id = {$timeAlias}.id AND " . self::isRepeatOf('own_row', CandidatePredictionCalculator::OWN_RECORD_VERSION) . "
            LEFT JOIN solving_time_prediction first_row ON first_row.time_id = {$timeAlias}.id AND " . self::isRepeatOf('first_row', CandidatePredictionCalculator::MODEL_VERSION);
    }
}
