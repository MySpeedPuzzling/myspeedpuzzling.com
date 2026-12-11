<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\PredictorKind;
use SpeedPuzzling\Web\Value\TimePredictionSource;

/**
 * What every time's stored pair/team predictions were made for (group_prediction_input - one fingerprint per time,
 * shared by every model version) and which versions have a row of the `group` predictor, live or not - the daily run
 * predicts a time again for a version only when that version has no row or the fingerprint changed
 * (docs/features/puzzle-intelligence/prediction-history.md "Pair and team predictions").
 */
readonly final class GetGroupPredictionInputs
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: array<int, bool>}> time id => fingerprint, model version => written live
     */
    public function all(): array
    {
        $inputs = [];

        foreach (
            $this->connection->iterateNumeric(
                'SELECT i.time_id, i.fingerprint, r.model_version, r.source
            FROM group_prediction_input i
            LEFT JOIN solving_time_prediction r ON r.time_id = i.time_id AND r.predictor = :predictor',
                ['predictor' => PredictorKind::Group->value],
            ) as $row
        ) {
            /** @var array{0: string, 1: string, 2: null|int|string, 3: null|string} $row */
            $inputs[$row[0]] ??= [$row[1], []];

            if ($row[2] !== null) {
                $inputs[$row[0]][1][(int) $row[2]] = $row[3] === TimePredictionSource::Live->value;
            }
        }

        return $inputs;
    }
}
