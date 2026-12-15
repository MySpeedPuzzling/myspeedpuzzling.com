<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetPlayerOwnRecord;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OwnRecordModel;
use SpeedPuzzling\Web\Value\OwnRecordPart;

/**
 * v12's fit and stored rows for the shown-model tests from v12 on.
 */
trait HasOwnRecordFit
{
    /**
     * Big terms: a miss, a break or a range read differently anywhere moves the numbers by seconds.
     */
    private static function ownRecordModel(): OwnRecordModel
    {
        return new OwnRecordModel(
            new OwnRecordPart([], ['intercept' => 0.07, 'record' => 0.31, 'size_record' => 0.23, 'away' => 0.17, 'returning' => 0.29], [1.02, 0.97, 1.03, 0.98]),
            new OwnRecordPart(['intercept' => 0.013, 'own' => 0.81, 'own_long' => 1.27, 'away' => 0.11], ['intercept' => -0.05, 'record' => 0.27, 'size_record' => 0.19, 'away' => 0.21, 'returning' => 0.33], [0.98, 1.01, 0.99, 1.04]),
        );
    }

    private function movedByOwnRecord(TimePredictionResult $shown, string $puzzleId): TimePredictionResult
    {
        /** @var array{pieces_count: int, gap: null|int|string} $row */
        $row = $this->db()->fetchAssociative("
            SELECT pieces_count, (
                SELECT floor(EXTRACT(EPOCH FROM CAST(:now AS timestamp) - max(COALESCE(finished_at, tracked_at))) / 86400) FROM puzzle_solving_time
                WHERE player_id = :player AND puzzle_id = puzzle.id AND puzzling_type = 'solo' AND suspicious = false AND unboxed = false AND seconds_to_solve IS NOT NULL
            ) AS gap
            FROM puzzle WHERE id = :puzzle
        ", ['player' => PlayerFixture::PLAYER_REGULAR, 'puzzle' => $puzzleId, 'now' => TestClock::FROZEN_NOW]);
        $record = $this->ownRecord()->ofPlayer(PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($record);
        $moved = $record->apply($shown, $row['pieces_count'], $shown->isPersonalized ? (int) $row['gap'] : null);
        self::assertNotNull($moved);
        self::assertNotEquals($shown, $moved, 'v12 moves every prediction here');

        return $moved;
    }

    private function storeRow(string $timeId, int $version, TimePredictionResult $result): void
    {
        $this->db()->executeStatement("DELETE FROM solving_time_prediction WHERE time_id = :id AND predictor = 'candidate' AND model_version = :version", ['id' => $timeId, 'version' => $version]);
        $this->db()->executeStatement("
            INSERT INTO solving_time_prediction (id, time_id, predictor, model_version, predictable, predicted_seconds, range50_low, range50_high, range80_low, range80_high, method, k_indices, difficulty_used, source, computed_at)
            VALUES (:row, :id, 'candidate', :version, true, :predicted, :low50, :high50, :low80, :high80, :method, :solvers, :difficulty, 'reconstructed', '2020-01-01')
        ", [
            'row' => Uuid::uuid7()->toString(),
            'id' => $timeId,
            'version' => $version,
            'predicted' => $result->predictedSeconds,
            'low50' => $result->rangeLowSeconds,
            'high50' => $result->rangeHighSeconds,
            'low80' => $result->range80LowSeconds,
            'high80' => $result->range80HighSeconds,
            'method' => $result->isPersonalized ? 'personal' : 'statistical',
            'solvers' => $result->kIndices,
            'difficulty' => $result->difficultyForPlayer,
        ]);
    }

    private function storeOwnRecordFit(OwnRecordModel $model): void
    {
        $this->db()->executeStatement("
            INSERT INTO prediction_model_fit (model_version, fitted_at, parameters) VALUES (12, '2020-01-01', CAST(:parameters AS jsonb))
            ON CONFLICT (model_version) DO UPDATE SET parameters = EXCLUDED.parameters
        ", ['parameters' => json_encode($model->toArray(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)]);
    }

    private function ownRecord(): GetPlayerOwnRecord
    {
        return self::getContainer()->get(GetPlayerOwnRecord::class);
    }
}
