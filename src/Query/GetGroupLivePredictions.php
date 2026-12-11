<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\PredictorKind;
use SpeedPuzzling\Web\Value\TimePredictionSource;

/**
 * The stored live pair/team predictions of a model version (predictor `group`, made by the daily run with the fit of
 * the day before, docs/features/puzzle-intelligence/prediction-history.md "Pair and team predictions") - what a time
 * split compares its replay with (`evaluate-group-predictions --live`). Read only.
 */
readonly final class GetGroupLivePredictions
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @return array<string, array{0: int, 1: int, 2: int, 3: int, 4: int}> time id => seconds: centre, 50 % low, 50 % high, 80 % low, 80 % high
     */
    public function byTime(int $modelVersion): array
    {
        $predictions = [];

        foreach (
            $this->connection->iterateNumeric(
                'SELECT time_id, predicted_seconds, range50_low, range50_high, range80_low, range80_high
            FROM solving_time_prediction
            WHERE predictor = :predictor AND model_version = :version AND source = :source AND predictable = true
                AND predicted_seconds > 0 AND range50_low > 0 AND range80_low > 0',
                ['predictor' => PredictorKind::Group->value, 'version' => $modelVersion, 'source' => TimePredictionSource::Live->value],
            ) as $row
        ) {
            /** @var array{0: string, 1: int|string, 2: int|string, 3: int|string, 4: int|string, 5: int|string} $row */
            $predictions[$row[0]] = [(int) $row[1], (int) $row[2], (int) $row[3], (int) $row[4], (int) $row[5]];
        }

        return $predictions;
    }
}
