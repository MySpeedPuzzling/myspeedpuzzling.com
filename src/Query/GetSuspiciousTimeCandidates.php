<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Generator;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\SuspicionCandidate;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionModel;
use SpeedPuzzling\Web\Services\SuspiciousTimes\SuspicionFingerprint;
use SpeedPuzzling\Web\Services\SuspiciousTimes\SuspiciousTimeClassifier;
use SpeedPuzzling\Web\Value\PredictorKind;
use SpeedPuzzling\Web\Value\PuzzlingType;
use SpeedPuzzling\Web\Value\ShownPredictionModel;
use SpeedPuzzling\Web\Value\SuspicionCheckOutcome;
use SpeedPuzzling\Web\Value\SuspicionDirection;
use SpeedPuzzling\Web\Value\SuspiciousTimeCaseStatus;

/**
 * The times the suspicious time scan checks (docs/features/suspicious-time-review.md, "Checks and versions"):
 * without a check, checked by another detector version, a different entry since (fingerprint), checked before a
 * moderator last set the puzzle's slow threshold, or no_data and solved recently enough to be judged once the player
 * has a level, or a pair/team result predicted since (an old result added today too) - but never a time a person decided about (a marked or trusted case) while its fingerprint is unchanged.
 * Optionally one puzzle only (right after its slow threshold changed): every time of it nobody decided about. Flagged times are not classified - the flag reconciliation
 * handles them. Results with a time only; pair/team results too, under their own detector version
 * (SuspiciousTimeClassifier::versionSql()).
 *
 * Each solo candidate carries what the classifier needs except the pace: the stored prediction (predictable = true)
 * of the statistical model - the shown columns, or, where the shown prediction is the candidate model's
 * (PREDICTION_SHOWN_MODEL = v7, prediction_model_version 7), the statistical side row written next to it, so the switch
 * never changes what the scan expects (ShownPredictionModel::statisticalVersionSql()) -
 * with the attempt a personal one was built on, the player's baseline for the piece count and the puzzle's difficulty
 * when its confidence is not insufficient; every candidate carries the puzzle's slow threshold while it is for the
 * puzzle's current piece count. Only for a time far faster than a personal prediction: whether an earlier
 * attempt of the puzzle has a pending or marked slow case (the prediction may be inflated by it) - a lookup for a few
 * hundred rows, CASE evaluates it for no other.
 *
 * A pair/team candidate carries the group model's prediction (predictor `group` of the shown model version) and whether
 * it was made at all for this very entry: the daily run writes a row for every pair/team result, also "not
 * predictable", and the fingerprint next to it (group_prediction_input) says for which entry. A new result has none
 * before that run, an edited one an outdated one - neither is "no prediction possible". Its people have a slow case
 * when any earlier result of the same puzzling team has one: the group model carries a line-up's own history over to
 * other puzzles.
 *
 * Streamed: the first run checks every result with a time (~510k on a copy of production), so the rows come through a
 * server-side cursor in pages and leave in batches of whole players - the pace fallback reads one player's results
 * once per batch.
 */
readonly final class GetSuspiciousTimeCandidates
{
    private const string CURSOR = 'suspicious_time_candidates';
    private const int FETCH_SIZE = 5000;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return Generator<int, list<SuspicionCandidate>> batches of whole players, at least $batchSize times each (but the last)
     */
    public function batches(DateTimeImmutable $noDataSince, int $batchSize, null|string $onlyPuzzleId = null): Generator
    {
        $batch = [];
        $lastPlayerId = null;

        foreach ($this->rows($noDataSince, $onlyPuzzleId) as $row) {
            $candidate = self::candidate($row);

            if (count($batch) >= $batchSize && $candidate->playerId !== $lastPlayerId) {
                yield $batch;
                $batch = [];
            }

            $batch[] = $candidate;
            $lastPlayerId = $candidate->playerId;
        }

        if ($batch !== []) {
            yield $batch;
        }
    }

    /**
     * Marked cases whose time is another entry now than the one the case is about (docs/features/suspicious-time-review.md,
     * "When the player edits a marked time"): changed without the edit form - a piece count fixed, a merge, an SQL
     * repair, an edit whose re-check failed. The candidates leave flagged times out, so the scan judges these again
     * on their own (MarkedTimeEditRecheck::afterOutsideChange()). Only flagged times - a cleared flag is the
     * reconciliation's.
     *
     * @return list<string> case ids
     */
    public function markedWithChangedEntry(): array
    {
        $fingerprint = SuspicionFingerprint::sql('pst', 'p');

        $query = <<<SQL
SELECT sc.id
FROM suspicious_time_case sc
INNER JOIN puzzle_solving_time pst ON pst.id = sc.time_id
INNER JOIN puzzle p ON p.id = pst.puzzle_id
WHERE sc.status = :marked
    AND pst.suspicious = true
    AND sc.fingerprint <> {$fingerprint}
ORDER BY sc.id
SQL;

        /** @var list<string> $caseIds */
        $caseIds = $this->database->fetchFirstColumn($query, ['marked' => SuspiciousTimeCaseStatus::Marked->value]);

        return $caseIds;
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    private function rows(DateTimeImmutable $noDataSince, null|string $onlyPuzzleId): Generator
    {
        if ($onlyPuzzleId !== null && !Uuid::isValid($onlyPuzzleId)) {
            return;
        }

        $fingerprint = SuspicionFingerprint::sql('pst', 'p');
        $decided = implode(', ', array_map(
            fn (SuspiciousTimeCaseStatus $status): string => $this->database->quote($status->value),
            SuspiciousTimeCaseStatus::decided(),
        ));
        $noData = $this->database->quote(SuspicionCheckOutcome::NoData->value);
        $openStatuses = implode(', ', array_map(
            fn (SuspiciousTimeCaseStatus $status): string => $this->database->quote($status->value),
            [SuspiciousTimeCaseStatus::Pending, SuspiciousTimeCaseStatus::Marked],
        ));
        $slow = $this->database->quote(SuspicionDirection::Slow->value);
        $fastFrom = SuspiciousTimeClassifier::PREDICTION_RAISE_RATIO;
        $version = SuspiciousTimeClassifier::versionSql('pst');
        $groupVersion = GroupPredictionModel::MODEL_VERSION;
        $group = $this->database->quote(PredictorKind::Group->value);
        // The stored row was made for this very entry - whether or not the puzzle was secret then
        $groupPredictionMade = 'group_input.fingerprint IN (' . GroupPredictionModel::fingerprintSql('pst', 'p', false) . ', ' . GroupPredictionModel::fingerprintSql('pst', 'p', true) . ')';
        // Inlined: a cursor declaration takes no bind parameters - an int and a formatted date, nothing a player typed
        $since = $this->database->quote($noDataSince->format('Y-m-d H:i:s'));
        // The statistical model's prediction of the time: the shown columns, unless the shown one is the candidate's
        // (then its statistical side row `stp`) - on every other row exactly the shown columns
        $candidateShown = ShownPredictionModel::candidateShownSql('pst');
        $predictable = "CASE WHEN {$candidateShown} THEN stp.predictable ELSE pst.predictable END";
        $predicted = "CASE WHEN {$candidateShown} THEN stp.predicted_seconds ELSE pst.predicted_seconds END";
        $statisticalVersion = ShownPredictionModel::statisticalVersionSql('pst');
        // One puzzle (a UUID, checked above): every time of it a person has not decided - its checks may be fresh
        $onlyPuzzle = $onlyPuzzleId !== null ? 'AND pst.puzzle_id = ' . $this->database->quote(strtolower($onlyPuzzleId)) : '';
        // The rest: a time without a current check. Checked in the very second the threshold was set counts as before
        // it - a run started then may have read the puzzle without it (timestamps are whole seconds)
        $notCurrent = $onlyPuzzleId !== null ? '' : <<<SQL
    AND (
        c.time_id IS NULL
        OR c.version <> {$version}
        OR c.fingerprint <> {$fingerprint}
        OR c.checked_at <= conf.confirmed_at
        OR (c.outcome = {$noData} AND COALESCE(pst.finished_at, pst.tracked_at) >= {$since})
        OR (c.outcome = {$noData} AND pst.puzzling_type <> 'solo' AND group_input.written_at >= c.checked_at)
    )
SQL;

        $query = <<<SQL
SELECT
    pst.id AS time_id,
    pst.player_id,
    pst.puzzle_id,
    p.pieces_count,
    pst.seconds_to_solve,
    pst.puzzling_type,
    EXTRACT(EPOCH FROM COALESCE(pst.finished_at, pst.tracked_at))::bigint AS solved_at,
    CASE
        WHEN pst.puzzling_type <> 'solo' THEN CASE WHEN group_prediction.predictable AND {$groupPredictionMade} THEN group_prediction.predicted_seconds END
        WHEN {$predictable} = true AND stp.difficulty_source IS DISTINCT FROM 'shrunk' AND stp.pace_source IS DISTINCT FROM 'scaled_500' THEN {$predicted}
    END AS predicted_seconds,
    pst.puzzling_type <> 'solo' AND group_prediction.time_id IS NOT NULL AND COALESCE({$groupPredictionMade}, false) AS group_prediction_made,
    pst.puzzling_team_id,
    CASE WHEN pst.puzzling_type = 'solo' AND {$predictable} = true THEN pst.prediction_last_time_seconds END AS previous_attempt_seconds,
    CASE
        WHEN pst.puzzling_type = 'solo' AND {$predictable} = true AND pst.prediction_last_time_seconds IS NOT NULL
            AND {$predicted} >= {$fastFrom} * pst.seconds_to_solve
        THEN EXISTS (
            SELECT 1
            FROM puzzle_solving_time earlier
            INNER JOIN suspicious_time_case earlier_case ON earlier_case.time_id = earlier.id
            WHERE earlier.player_id = pst.player_id
                AND earlier.puzzle_id = pst.puzzle_id
                AND earlier.puzzling_type = 'solo'
                AND earlier.id <> pst.id
                AND (COALESCE(earlier.finished_at, earlier.tracked_at), earlier.tracked_at) < (COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at)
                AND earlier_case.direction = {$slow}
                AND earlier_case.status IN ({$openStatuses})
        )
        WHEN pst.puzzling_type <> 'solo' AND group_prediction.predictable
            AND group_prediction.predicted_seconds >= {$fastFrom} * pst.seconds_to_solve
        THEN EXISTS (
            SELECT 1
            FROM puzzle_solving_time earlier
            INNER JOIN suspicious_time_case earlier_case ON earlier_case.time_id = earlier.id
            WHERE earlier.puzzling_team_id = pst.puzzling_team_id
                AND earlier.id <> pst.id
                AND (COALESCE(earlier.finished_at, earlier.tracked_at), earlier.tracked_at) < (COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at)
                AND earlier_case.direction = {$slow}
                AND earlier_case.status IN ({$openStatuses})
        )
        ELSE false
    END AS previous_attempt_raised_slow,
    CASE WHEN pst.puzzling_type = 'solo' THEN pb.baseline_seconds END AS baseline_seconds,
    CASE WHEN pst.puzzling_type = 'solo' AND pd.confidence <> 'insufficient' THEN pd.difficulty_score END AS difficulty_score,
    CASE WHEN conf.pieces_count = p.pieces_count THEN conf.slow_threshold END AS slow_threshold,
    {$fingerprint} AS fingerprint,
    sc.id AS case_id,
    sc.status AS case_status
FROM puzzle_solving_time pst
INNER JOIN puzzle p ON p.id = pst.puzzle_id
LEFT JOIN suspicious_time_check c ON c.time_id = pst.id
LEFT JOIN suspicious_time_case sc ON sc.time_id = pst.id
LEFT JOIN player_baseline pb ON pb.player_id = pst.player_id AND pb.pieces_count = p.pieces_count
LEFT JOIN puzzle_difficulty pd ON pd.puzzle_id = pst.puzzle_id
LEFT JOIN suspicious_time_puzzle_confirmation conf ON conf.puzzle_id = pst.puzzle_id
-- A first try's stored prediction counts only as v2 made them: on a rated puzzle and the player's own pace - one resting
-- on a few indices shrunk toward a prior or on the 500-piece pace scaled to a thin size (prediction model v3,
-- solving_time_prediction.difficulty_source / pace_source) is no expectation for the verification
LEFT JOIN solving_time_prediction stp ON stp.time_id = pst.id AND stp.predictor = 'statistical' AND stp.model_version = {$statisticalVersion}
-- Pairs and teams: what the group model expected of these people as of the solve, one row per result once the daily run saw it
LEFT JOIN solving_time_prediction group_prediction ON group_prediction.time_id = pst.id AND group_prediction.predictor = {$group} AND group_prediction.model_version = {$groupVersion}
LEFT JOIN group_prediction_input group_input ON group_input.time_id = pst.id
WHERE pst.seconds_to_solve > 0
    AND pst.suspicious = false
    -- An imported event result nobody has claimed yet is nobody's to judge (docs/features/event-results-import/README.md)
    AND pst.player_id IS NOT NULL
    AND p.pieces_count > 0
    {$onlyPuzzle}
{$notCurrent}
    AND (sc.id IS NULL OR sc.status NOT IN ({$decided}) OR sc.fingerprint <> {$fingerprint})
ORDER BY pst.player_id, pst.id
SQL;

        // A cursor lives in a transaction - the scan's handler has one (doctrine_transaction). Anything else reads it at once.
        if ($this->database->isTransactionActive() === false) {
            yield from $this->database->executeQuery($query)->iterateAssociative();

            return;
        }

        // A full pass, planned for the whole result with hash joins (~1.5 s on a copy of production). Left to itself
        // the planner optimises a cursor for its first rows - right after a mass change of the checks, on statistics
        // not yet refreshed, that picked nested loops which ran for many minutes. The plan is fixed at DECLARE, so the
        // settings go back to their defaults for the rest of the transaction right after it. One puzzle's times are
        // a few index lookups - hash joins would read every time there is.
        if ($onlyPuzzleId === null) {
            $this->database->executeStatement('SET LOCAL cursor_tuple_fraction = 1.0');
            $this->database->executeStatement('SET LOCAL enable_nestloop = off');
        }

        $this->database->executeStatement('DECLARE ' . self::CURSOR . ' NO SCROLL CURSOR FOR ' . $query);

        if ($onlyPuzzleId === null) {
            $this->database->executeStatement('SET LOCAL enable_nestloop TO DEFAULT');
            $this->database->executeStatement('SET LOCAL cursor_tuple_fraction TO DEFAULT');
        }

        try {
            do {
                $rows = $this->database->fetchAllAssociative('FETCH FORWARD ' . self::FETCH_SIZE . ' FROM ' . self::CURSOR);

                yield from $rows;
            } while (count($rows) === self::FETCH_SIZE);
        } finally {
            // The cursor dies with the transaction anyway - closed now so the same transaction can scan again (tests).
            // After a failed statement the transaction is aborted and refuses the CLOSE: nothing left to clean up then.
            try {
                $this->database->executeStatement('CLOSE ' . self::CURSOR);
            } catch (DBALException) {
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function candidate(array $row): SuspicionCandidate
    {
        /** @var array{time_id: string, player_id: string, puzzle_id: string, pieces_count: int|string, seconds_to_solve: int|string, puzzling_type: string, solved_at: int|string, predicted_seconds: null|int|string, previous_attempt_seconds: null|int|string, previous_attempt_raised_slow: bool, group_prediction_made: bool, puzzling_team_id: null|string, baseline_seconds: null|int|string, difficulty_score: null|float|string, slow_threshold: null|float|string, fingerprint: string, case_id: null|string, case_status: null|string} $row */

        return new SuspicionCandidate(
            timeId: $row['time_id'],
            playerId: $row['player_id'],
            puzzleId: $row['puzzle_id'],
            piecesCount: (int) $row['pieces_count'],
            seconds: (int) $row['seconds_to_solve'],
            puzzlingType: PuzzlingType::from($row['puzzling_type']),
            solvedAt: (int) $row['solved_at'],
            predictedSeconds: $row['predicted_seconds'] === null ? null : (int) $row['predicted_seconds'],
            previousAttemptSeconds: $row['previous_attempt_seconds'] === null ? null : (int) $row['previous_attempt_seconds'],
            previousAttemptRaisedSlow: $row['previous_attempt_raised_slow'],
            baselineSeconds: $row['baseline_seconds'] === null ? null : (int) $row['baseline_seconds'],
            difficultyScore: $row['difficulty_score'] === null ? null : (float) $row['difficulty_score'],
            fingerprint: $row['fingerprint'],
            caseId: $row['case_id'],
            caseStatus: $row['case_status'] === null ? null : SuspiciousTimeCaseStatus::from($row['case_status']),
            slowThreshold: $row['slow_threshold'] === null ? null : (float) $row['slow_threshold'],
            groupPredictionMade: $row['group_prediction_made'],
            puzzlingTeamId: $row['puzzling_team_id'],
        );
    }
}
