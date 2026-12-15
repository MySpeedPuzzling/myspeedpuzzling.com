<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use Doctrine\DBAL\Connection;

/**
 * A repeat whose shown prediction is v12's, with the fit and the rows the recap's line about a break from puzzling reads.
 */
trait StoresAnOwnRecordPrediction
{
    /**
     * @param int $high80 the top of v12's 80 % range; v11's is 7200 (both from 5700)
     * @param float $awayWidth how much a break widens the range (the fit's width term)
     */
    private static function storeOwnRecordPrediction(Connection $database, string $timeId, int $high80 = 7300, float $awayWidth = 0.17): void
    {
        $part = ['centre' => ['intercept' => 0.0], 'width' => ['intercept' => 0.0, 'away' => $awayWidth], 'calibration' => [1.0, 1.0, 1.0, 1.0]];

        foreach ([7 => ['repeat_skill' => ['x' => 1], 'repeat_correction_v10' => ['x' => 1], 'repeat_refinement' => ['x' => 1]], 12 => ['first_try' => $part, 'repeat' => $part]] as $version => $parameters) {
            $database->executeStatement("
                INSERT INTO prediction_model_fit (model_version, fitted_at, parameters) VALUES (:version, '2020-01-01', CAST(:parameters AS jsonb))
                ON CONFLICT (model_version) DO UPDATE SET parameters = EXCLUDED.parameters
            ", ['version' => $version, 'parameters' => json_encode($parameters, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)]);
        }

        $database->executeStatement("DELETE FROM solving_time_prediction WHERE time_id = :id AND predictor = 'candidate'", ['id' => $timeId]);

        foreach ([11 => 7200, 12 => $high80] as $version => $high) {
            $database->executeStatement("
                INSERT INTO solving_time_prediction (id, time_id, predictor, model_version, predictable, predicted_seconds, range50_low, range50_high, range80_low, range80_high, method, source, computed_at)
                VALUES (gen_uuid_v7(), :id, 'candidate', :version, true, 6300, 6000, 6600, 5700, :high, 'personal', 'live', '2020-01-01')
            ", ['id' => $timeId, 'version' => $version, 'high' => $high]);
        }
    }
}
