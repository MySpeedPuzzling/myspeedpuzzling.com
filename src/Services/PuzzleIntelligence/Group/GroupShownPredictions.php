<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Group;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Repository\SolvingTimePredictionRecordRepository;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\StatisticalInputsSql;
use SpeedPuzzling\Web\Value\PredictorKind;

/**
 * Keeps the frozen pair/team predictions (`group_shown`, GroupShownPredictor) true to what they were made for
 * (docs/features/pair-team-predictions/README.md "Storage of the shown pair/team prediction"): a row is never rewritten
 * - when the time's fingerprint (GroupShownPredictor::fingerprintOf(): line-up, puzzle, day, first try, unboxed,
 * secret) is no longer the one stored, the row is removed, never recomputed.
 *
 * - forgetIfChanged(): the edit handler, right after the edit - an entity read and remove only when it changed;
 * - sweep(): the daily run (GroupModelRecalculator) - also what no handler sees: raw rewrites of the line-up
 *   (PuzzlingTeamMemberConversion), a puzzle merge, a first try moved to another result, a puzzle made secret, a time
 *   that became solo. It compares fingerprints, never "still in the model's result set": a time marked for verification
 *   or without seconds drops out of that set and must keep its prediction.
 */
readonly final class GroupShownPredictions
{
    private const int BATCH = 500;

    public function __construct(
        private Connection $connection,
        private SolvingTimePredictionRecordRepository $records,
    ) {
    }

    /**
     * @param null|string $fingerprintBefore GroupShownPredictor::fingerprintOf() before the edit (null = it was solo)
     */
    public function forgetIfChanged(PuzzleSolvingTime $time, null|string $fingerprintBefore): void
    {
        if ($fingerprintBefore === null || GroupShownPredictor::fingerprintOf($time) === $fingerprintBefore) {
            return;
        }

        foreach ($this->records->groupShownOf($time->id->toString()) as $record) {
            $this->records->delete($record);
        }
    }

    /**
     * A genuine bulk operation (CLAUDE.md "The write model works with PHP objects" - the exception): every `group_shown`
     * row read in one statement as plain columns, the stale ones deleted by id in batches - never loaded as entities.
     *
     * @return int rows removed
     */
    public function sweep(DateTimeImmutable $now): int
    {
        $notSecret = StatisticalInputsSql::NOT_SECRET;
        $stale = [];

        // The time's columns exactly as GroupResultSetLoader reads them (GetGroupPredictionResults), so the fingerprint
        // is computed the same way; suspicious / without seconds deliberately not filtered (see above)
        foreach (
            $this->connection->iterateAssociative(
                "SELECT
                    r.id,
                    r.fingerprint,
                    CAST(pst.puzzling_team_id AS text) AS team_id,
                    pst.puzzling_type,
                    CAST(pst.puzzle_id AS text) AS puzzle_id,
                    p.pieces_count,
                    EXTRACT(EPOCH FROM COALESCE(pst.finished_at, pst.tracked_at)) AS solved_ts,
                    pst.first_attempt,
                    pst.unboxed,
                    NOT ({$notSecret}) AS secret
                FROM solving_time_prediction r
                JOIN puzzle_solving_time pst ON pst.id = r.time_id
                JOIN puzzle p ON p.id = pst.puzzle_id
                WHERE r.predictor = :predictor",
                ['predictor' => PredictorKind::GroupShown->value, 'now' => $now->format('Y-m-d H:i:s')],
            ) as $row
        ) {
            /** @var array{id: string, fingerprint: null|string, team_id: null|string, puzzling_type: string, puzzle_id: string, pieces_count: int|string, solved_ts: float|int|string, first_attempt: bool|int|string, unboxed: bool|int|string, secret: bool|int|string} $row */
            $current = $row['team_id'] === null || $row['puzzling_type'] === 'solo'
                ? null
                : GroupPredictionModel::fingerprint($row['team_id'], $row['puzzle_id'], (int) $row['pieces_count'], (float) $row['solved_ts'], self::bool($row['first_attempt']), self::bool($row['unboxed']), self::bool($row['secret']));

            if ($current === null || $current !== $row['fingerprint']) {
                $stale[] = $row['id'];
            }
        }

        foreach (array_chunk($stale, self::BATCH) as $chunk) {
            $this->connection->executeStatement(
                'DELETE FROM solving_time_prediction WHERE predictor = :predictor AND id IN (:ids)',
                ['predictor' => PredictorKind::GroupShown->value, 'ids' => $chunk],
                ['ids' => ArrayParameterType::STRING],
            );
        }

        return count($stale);
    }

    private static function bool(bool|int|string $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }
}
