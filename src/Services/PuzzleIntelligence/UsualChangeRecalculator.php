<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\UsualChangeFitRejected;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\UsualChangeEvaluation;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\UsualChangeFitter;
use SpeedPuzzling\Web\Value\PredictedSolve;
use SpeedPuzzling\Web\Value\UsualChangeModel;

/**
 * v13's daily fit (README "Candidate v13"): on v12's and v7's repeats as they are stored (UsualChangeSql). It writes its own
 * prediction_model_fit row (CandidatePredictionCalculator::USUAL_CHANGE_VERSION); until v12's rows are filled in
 * (REPEATS_FILLED) and without enough of them it writes nothing and the stored fit stays.
 *
 * The solves come through a cursor, twice, and only the window's few numbers of each are kept.
 */
readonly final class UsualChangeRecalculator
{
    /**
     * The share of the repeats (v7's) that must have their v12 row: a player's history with holes looks empty - and live v13
     * rows made by a fit on such histories would stay
     */
    private const float REPEATS_FILLED = 0.95;

    public function __construct(
        private Connection $connection,
        private UsualChangeFitter $fitter = new UsualChangeFitter(),
    ) {
    }

    /**
     * @throws UsualChangeFitRejected a fit that cannot be right - nothing is written, the last one stays
     */
    public function fit(DateTimeImmutable $now): null|UsualChangeModel
    {
        $model = $this->areRepeatsFilled() ? $this->fitter->fit($this->solves(...), UsualChange::epoch($now)) : null;

        if ($model === null) {
            return null;
        }

        if ($model->problem() !== null) {
            throw new UsualChangeFitRejected($model->problem());
        }

        $this->connection->executeStatement('
            INSERT INTO prediction_model_fit (model_version, fitted_at, parameters) VALUES (:version, :now, CAST(:parameters AS jsonb))
            ON CONFLICT (model_version) DO UPDATE SET fitted_at = EXCLUDED.fitted_at, parameters = EXCLUDED.parameters
        ', [
            'version' => CandidatePredictionCalculator::USUAL_CHANGE_VERSION,
            'now' => $now->format('Y-m-d H:i:s'),
            // Throws on NAN and INF: a broken fit never replaces a good one
            'parameters' => json_encode($model->toArray(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        ]);

        return $model;
    }

    /**
     * v13 fitted on the stored rows before $cut and measured on the repeats from it on, against v12. On the stored rows: a
     * v12 reconstructed by a later fit has seen the weeks after the cut, so v12 looks better here than it was - the
     * difference to v13 is what counts (the fits made only before the cut: ai-opportunities/tools/e14).
     *
     * @return list<array<string, int|float|string>>
     */
    public function evaluate(DateTimeImmutable $cut, null|DateTimeImmutable $until): array
    {
        $from = UsualChange::epoch($cut);
        $to = $until !== null ? UsualChange::epoch($until) : INF;
        $model = $this->fitter->fit($this->solves(...), $from);
        $evaluation = new UsualChangeEvaluation();

        if ($model === null) {
            return [];
        }

        foreach (UsualChangeFitter::repeats($this->solves()) as [$solve, $last, $known]) {
            if ($solve->solved >= $from && $solve->solved < $to) {
                $evaluation->add($solve, $last, $known, $model);
            }
        }

        return $evaluation->rows();
    }

    /**
     * Every solve that counts with its predictions, by player, then in the (solved, tracked) order.
     *
     * @return iterable<PredictedSolve>
     */
    public function solves(): iterable
    {
        /** @var array{player_id: string, puzzle_id: string, seconds_to_solve: int|string, solved_ts: float|string, tracked_ts: float|string, v12: null|int|string, v7: null|int|string, range80_low: null|int|string, range50_low: null|int|string, range50_high: null|int|string, range80_high: null|int|string} $row */
        foreach (
            CursorRows::iterate($this->connection, '
            SELECT pst.player_id, pst.puzzle_id, pst.seconds_to_solve,
                EXTRACT(EPOCH FROM COALESCE(pst.finished_at, pst.tracked_at)) AS solved_ts,
                EXTRACT(EPOCH FROM pst.tracked_at) AS tracked_ts,
                own_row.predicted_seconds AS v12, first_row.predicted_seconds AS v7,
                own_row.range80_low, own_row.range50_low, own_row.range50_high, own_row.range80_high
            FROM puzzle_solving_time pst
            ' . UsualChangeSql::predictionJoins('pst') . '
            WHERE pst.player_id IS NOT NULL
                AND ' . OwnRecordSql::countsAsResult('pst') . '
            ORDER BY pst.player_id, COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at, pst.id
        ') as $row
        ) {
            $number = static fn (null|int|string $value): null|int => $value !== null ? (int) $value : null;

            yield new PredictedSolve(
                player: $row['player_id'],
                puzzle: $row['puzzle_id'],
                seconds: (int) $row['seconds_to_solve'],
                solved: (float) $row['solved_ts'],
                tracked: (float) $row['tracked_ts'],
                v12: $number($row['v12']),
                v7: $number($row['v7']),
                low80: $number($row['range80_low']),
                low50: $number($row['range50_low']),
                high50: $number($row['range50_high']),
                high80: $number($row['range80_high']),
            );
        }
    }

    private function areRepeatsFilled(): bool
    {
        /** @var array{repeats: int|string, filled: int|string} $row */
        $row = $this->connection->fetchAssociative('
            SELECT count(*) AS repeats, count(own_row.id) AS filled
            FROM puzzle_solving_time pst
            ' . UsualChangeSql::predictionJoins('pst') . '
            WHERE first_row.id IS NOT NULL AND ' . OwnRecordSql::countsAsResult('pst'));

        return (int) $row['filled'] >= self::REPEATS_FILLED * (int) $row['repeats'];
    }
}
