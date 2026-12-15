<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\OwnRecordFitRejected;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\OwnRecordEvaluation;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\OwnRecordFitter;
use SpeedPuzzling\Web\Value\CandidateFeatures;
use SpeedPuzzling\Web\Value\OwnRecordModel;
use SpeedPuzzling\Web\Value\OwnRecordPart;
use SpeedPuzzling\Web\Value\OwnRecordRow;
use SpeedPuzzling\Web\Value\PiecesGroup;
use SpeedPuzzling\Web\Value\PredictorKind;
use SpeedPuzzling\Web\Value\TimePredictionMethod;

/**
 * v12's daily fit (README "Candidate v12"): on the base predictions as they are stored (OwnRecordSql) - the window's last 12
 * months, every player's record from all their history. It writes its own prediction_model_fit row
 * (CandidatePredictionCalculator::OWN_RECORD_VERSION); until v11's rows are filled in (REPEATS_FILLED) and without enough of
 * them it writes nothing and the stored fit stays.
 *
 * The rows come through a cursor, one kind after the other, and only the window's few numbers of each are kept.
 */
readonly final class OwnRecordRecalculator
{
    /**
     * The share of the repeats (v7's personal rows) that must have their v11 row: live adds alone give enough rows for a fit
     * within days, but of players whose histories still look empty - and live v12 rows made by such a fit would stay
     */
    private const float REPEATS_FILLED = 0.95;

    public function __construct(
        private Connection $connection,
        private OwnRecordFitter $fitter = new OwnRecordFitter(),
    ) {
    }

    /**
     * @throws OwnRecordFitRejected a fit that cannot be right - nothing is written, the last one stays
     */
    public function fit(DateTimeImmutable $now): null|OwnRecordModel
    {
        if ($this->areRepeatsFilled() === false) {
            return null;
        }

        $until = (float) $now->getTimestamp();
        $from = (float) $now->modify('-' . PredictionModelRecalculator::FIT_WINDOW_MONTHS . ' months')->getTimestamp();
        $activity = $this->activity();
        $features = CandidateFeatures::kept();
        $firstTry = $this->fitter->fit(OwnRecordFitter::withInputs($this->rows(false), $activity), $from, $until, $features, false);
        $repeat = $firstTry !== null ? $this->fitter->fit(OwnRecordFitter::withInputs($this->rows(true), $activity), $from, $until, $features, true) : null;

        if ($firstTry === null || $repeat === null) {
            return null;
        }

        $model = new OwnRecordModel($firstTry, $repeat);

        foreach (['first tries' => $firstTry, 'repeats' => $repeat] as $kind => $part) {
            if ($part->problem() !== null) {
                throw new OwnRecordFitRejected(sprintf('%s: %s', $kind, $part->problem()));
            }
        }

        $this->connection->executeStatement('
            INSERT INTO prediction_model_fit (model_version, fitted_at, parameters) VALUES (:version, :now, CAST(:parameters AS jsonb))
            ON CONFLICT (model_version) DO UPDATE SET fitted_at = EXCLUDED.fitted_at, parameters = EXCLUDED.parameters
        ', [
            'version' => CandidatePredictionCalculator::OWN_RECORD_VERSION,
            'now' => $now->format('Y-m-d H:i:s'),
            // Throws on NAN and INF: a broken fit never replaces a good one
            'parameters' => json_encode($model->toArray(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        ]);

        return $model;
    }

    private function areRepeatsFilled(): bool
    {
        /** @var array{repeats: int|string, filled: int|string} $row */
        $row = $this->connection->fetchAssociative("
            SELECT count(*) AS repeats, count(refined.id) AS filled
            FROM solving_time_prediction candidate
            LEFT JOIN solving_time_prediction refined
                ON refined.time_id = candidate.time_id AND refined.predictor = candidate.predictor AND refined.model_version = :refined
            WHERE candidate.predictor = :predictor AND candidate.model_version = :base AND candidate.predictable = true AND candidate.method = :personal
        ", [
            'predictor' => PredictorKind::Candidate->value,
            'base' => CandidatePredictionCalculator::MODEL_VERSION,
            'refined' => CandidatePredictionCalculator::REFINED_REPEAT_VERSION,
            'personal' => TimePredictionMethod::Personal->value,
        ]);

        return (int) $row['filled'] >= self::REPEATS_FILLED * (int) $row['repeats'];
    }

    /**
     * v12 fitted on the 12 months before $cut and measured on the solves from it on, against the base it moves - and the
     * same without each of its parts (CandidateFeatures::OWN_RECORD). On the stored rows: a base reconstructed by a later fit
     * has seen the weeks after the cut, so the base looks better here than it was - the difference to v12 is what counts.
     *
     * @return list<array<string, int|float|string>>
     */
    public function evaluate(DateTimeImmutable $cut, null|DateTimeImmutable $until): array
    {
        $activity = $this->activity();
        $from = (float) $cut->modify('-' . PredictionModelRecalculator::FIT_WINDOW_MONTHS . ' months')->getTimestamp();
        $cutAt = (float) $cut->getTimestamp();
        $result = [];

        foreach (['first tries' => false, 'repeats' => true] as $kind => $repeat) {
            foreach ([null, ...CandidateFeatures::OWN_RECORD] as $without) {
                // A first try has no centre of its own in v12
                if ($repeat === false && in_array($without, OwnRecordPart::CENTRE_TERMS, true)) {
                    continue;
                }

                $part = $this->fitter->fit(OwnRecordFitter::withInputs($this->rows($repeat), $activity), $from, $cutAt, CandidateFeatures::without($without !== null ? [$without] : []), $repeat);

                if ($part === null) {
                    continue;
                }

                $evaluation = new OwnRecordEvaluation();

                foreach (OwnRecordFitter::withInputs($this->rows($repeat), $activity) as [$row, $inputs]) {
                    if ($row->solved >= $cutAt && ($until === null || $row->solved < (float) $until->getTimestamp()) && ($repeat === false || $row->gapDays !== null)) {
                        $evaluation->add($row, $inputs, $part);
                    }
                }

                foreach ($evaluation->rows() as $row) {
                    $result[] = ['kind' => $kind, 'model' => $without !== null ? 'without ' . $without : 'v12', ...$row];
                }
            }
        }

        return $result;
    }

    /**
     * Every base prediction of one kind, by player, then in the (solved, tracked) order - public for the parity test with the
     * live reader and the reconstruction.
     *
     * @return iterable<OwnRecordRow>
     */
    public function rows(bool $repeat): iterable
    {
        // The last solve of the puzzle over every qualifying one, whether it has a base row or not (the personal
        // prediction's rule) - only the repeats need it
        $from = $repeat
            ? "(
                SELECT pst.*, LAG(COALESCE(pst.finished_at, pst.tracked_at)) OVER (
                    PARTITION BY pst.player_id, pst.puzzle_id ORDER BY COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at, pst.id
                ) AS last_solved
                FROM puzzle_solving_time pst
                WHERE " . OwnRecordSql::countsAsResult('pst') . '
            )'
            : '(SELECT pst.*, NULL AS last_solved FROM puzzle_solving_time pst WHERE ' . OwnRecordSql::countsAsResult('pst') . ')';

        /** @var array{player_id: string, pieces_count: int|string, seconds_to_solve: int|string, solved_ts: float|string, tracked_ts: float|string, last_solved_ts: null|float|string, predicted_seconds: int|string, range80_low: int|string, range50_low: int|string, range50_high: int|string, range80_high: int|string, k_indices: null|int|string, difficulty_used: null|float|string} $row */
        foreach (
            CursorRows::iterate($this->connection, "
            SELECT pst.player_id, p.pieces_count, pst.seconds_to_solve,
                EXTRACT(EPOCH FROM COALESCE(pst.finished_at, pst.tracked_at)) AS solved_ts,
                EXTRACT(EPOCH FROM pst.tracked_at) AS tracked_ts,
                EXTRACT(EPOCH FROM CAST(pst.last_solved AS timestamp)) AS last_solved_ts,
                base.predicted_seconds, base.range80_low, base.range50_low, base.range50_high, base.range80_high, base.k_indices, base.difficulty_used
            FROM {$from} pst
            JOIN puzzle p ON p.id = pst.puzzle_id
            JOIN solving_time_prediction base ON base.time_id = pst.id AND " . OwnRecordSql::isBase('base', $repeat) . '
            WHERE pst.player_id IS NOT NULL
                AND base.predicted_seconds > 0 AND base.range80_low > 0 AND base.range80_high > base.range80_low
            ORDER BY pst.player_id, COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at, pst.id
        ') as $row
        ) {
            $solved = (float) $row['solved_ts'];

            yield new OwnRecordRow(
                player: $row['player_id'],
                solved: $solved,
                tracked: (float) $row['tracked_ts'],
                seconds: (int) $row['seconds_to_solve'],
                predicted: (int) $row['predicted_seconds'],
                low80: (int) $row['range80_low'],
                low50: (int) $row['range50_low'],
                high50: (int) $row['range50_high'],
                high80: (int) $row['range80_high'],
                group: PiecesGroup::fromPiecesCount((int) $row['pieces_count']),
                gapDays: $row['last_solved_ts'] !== null ? max(0, (int) floor(($solved - (float) $row['last_solved_ts']) / 86400)) : null,
                solvers: $row['k_indices'] !== null ? (int) $row['k_indices'] : null,
                difficulty: $row['difficulty_used'] !== null ? (float) $row['difficulty_used'] : null,
            );
        }
    }

    /**
     * When every player puzzled at all - solo, in a pair or a team, timed or not (OwnRecordSql::tookPart()'s rule for
     * everybody at once).
     *
     * @return array<string, list<float>> player => solved, tracked, solved, tracked … oldest first
     */
    public function activity(): array
    {
        $activity = [];

        /** @var array{player_id: string, solved_ts: float|string, tracked_ts: float|string} $row */
        foreach (
            CursorRows::iterate($this->connection, "
            SELECT member.player_id,
                EXTRACT(EPOCH FROM COALESCE(pst.finished_at, pst.tracked_at)) AS solved_ts,
                EXTRACT(EPOCH FROM pst.tracked_at) AS tracked_ts
            FROM puzzle_solving_time pst
            CROSS JOIN LATERAL (
                SELECT pst.player_id
                UNION
                SELECT CAST(puzzler ->> 'player_id' AS uuid)
                FROM jsonb_array_elements(CASE WHEN jsonb_typeof(pst.team::jsonb -> 'puzzlers') = 'array' THEN pst.team::jsonb -> 'puzzlers' ELSE '[]'::jsonb END) puzzler
            ) member
            WHERE member.player_id IS NOT NULL
            ORDER BY member.player_id, COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at, pst.id
        ") as $row
        ) {
            $activity[$row['player_id']][] = (float) $row['solved_ts'];
            $activity[$row['player_id']][] = (float) $row['tracked_ts'];
        }

        return $activity;
    }
}
