<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Model;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\CursorRows;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RepeatResiduals;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;
use SpeedPuzzling\Web\Value\PiecesGroup;

/**
 * Every repeat with a stored personal prediction, each with the player's repeat spread right before it (their last
 * 20 repeat residuals, RepeatResiduals) - what the daily fit calibrates repeat windows on and the evaluation measures
 * them with. A repeat's centre is the statistical model's (Holt) in every model version - v8 moves it from there - so the
 * statistical side row of a candidate-shown time is the centre (RepeatResiduals::storedPersonalSql()). v8's repeat
 * (RepeatSkillModel) also reads who solved what when and how many times before (player, puzzle, pieces, tracked,
 * previousSolves): its first-try view of the puzzle as of the solve.
 */
final class RepeatHistory
{
    /** @var list<float> */
    public array $solved = [];
    /** @var list<int> */
    public array $seconds = [];
    /** @var list<int> */
    public array $predicted = [];
    /** @var list<float> the player's repeat spread before the solve */
    public array $spread = [];
    /** @var list<PiecesGroup> */
    public array $group = [];
    /** @var list<int> whole days since the player's previous solve of the puzzle (the candidate's gap bucket) */
    public array $gapDays = [];
    /** @var list<string> */
    public array $player = [];
    /** @var list<string> */
    public array $puzzle = [];
    /** @var list<int> */
    public array $pieces = [];
    /** @var list<float> */
    public array $tracked = [];
    /** @var list<int> the player's solves of the puzzle before this one (the personal prediction's rule) */
    public array $previousSolves = [];
    /** @var list<null|float> the moment of the previous one */
    public array $previousSolved = [];

    /**
     * @param float $from only repeats solved from then on are kept (the spread before them still comes from the whole history)
     */
    public static function load(Connection $connection, float $from): self
    {
        $history = new self();

        // The previous solve comes from every solo time a personal prediction counts (not suspicious, not unboxed) - the
        // rows themselves are the same as without it
        // Through a cursor: every solo time with a personal prediction (the whole history), ~40 MB in the client library otherwise
        // The stored centre of a repeat: the statistical model's, whichever model was shown (RepeatResiduals::storedPersonalSql())
        $stored = RepeatResiduals::storedPersonalSql('pst');
        $rows = CursorRows::iterate($connection, "
            SELECT player_id, puzzle_id, pieces_count, seconds_to_solve, predicted_seconds, solved_ts, tracked_ts, previous_solved_ts, previous_solves
            FROM (
                SELECT pst.player_id, pst.puzzle_id, p.pieces_count, EXTRACT(EPOCH FROM pst.tracked_at) AS tracked_ts, pst.seconds_to_solve, {$stored} AS predicted_seconds, pst.predictable, pst.prediction_method,
                    pst.tracked_at, pst.id,
                    COALESCE(pst.finished_at, pst.tracked_at) AS solve_moment,
                    EXTRACT(EPOCH FROM COALESCE(pst.finished_at, pst.tracked_at)) AS solved_ts,
                    EXTRACT(EPOCH FROM LAG(COALESCE(pst.finished_at, pst.tracked_at)) OVER (
                        PARTITION BY pst.player_id, pst.puzzle_id
                        ORDER BY COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at, pst.id
                    )) AS previous_solved_ts,
                    ROW_NUMBER() OVER (
                        PARTITION BY pst.player_id, pst.puzzle_id
                        ORDER BY COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at, pst.id
                    ) - 1 AS previous_solves
                FROM puzzle_solving_time pst
                JOIN puzzle p ON p.id = pst.puzzle_id
                WHERE pst.puzzling_type = 'solo'
                    AND pst.player_id IS NOT NULL
                    AND pst.suspicious = false
                    AND pst.unboxed = false
                    AND pst.seconds_to_solve IS NOT NULL
            ) solo
            WHERE seconds_to_solve > 0
                AND predictable = true
                AND prediction_method = 'personal'
                AND predicted_seconds > 0
            ORDER BY player_id, solve_moment, tracked_at, id
        ");

        $player = null;
        $residuals = [];

        foreach ($rows as $row) {
            /** @var array{player_id: string, puzzle_id: string, pieces_count: int|string, seconds_to_solve: int|string, predicted_seconds: int|string, solved_ts: float|int|string, tracked_ts: float|int|string, previous_solved_ts: null|float|int|string, previous_solves: int|string} $row */
            if ($row['player_id'] !== $player) {
                $player = $row['player_id'];
                $residuals = [];
            }

            $seconds = (int) $row['seconds_to_solve'];
            $predicted = (int) $row['predicted_seconds'];
            $solved = (float) $row['solved_ts'];

            if ($solved >= $from) {
                $history->solved[] = $solved;
                $history->seconds[] = $seconds;
                $history->predicted[] = $predicted;
                $history->spread[] = TimePredictionCalculator::playerSpread($residuals);
                $history->group[] = PiecesGroup::fromPiecesCount((int) $row['pieces_count']);
                $history->gapDays[] = $row['previous_solved_ts'] !== null ? max(0, (int) floor(($solved - (float) $row['previous_solved_ts']) / 86400)) : 0;
                $history->player[] = $row['player_id'];
                $history->puzzle[] = $row['puzzle_id'];
                $history->pieces[] = (int) $row['pieces_count'];
                $history->tracked[] = (float) $row['tracked_ts'];
                $history->previousSolves[] = (int) $row['previous_solves'];
                $history->previousSolved[] = $row['previous_solved_ts'] !== null ? (float) $row['previous_solved_ts'] : null;
            }

            $residuals[] = RepeatResiduals::residual($seconds, $predicted);

            if (count($residuals) > RepeatResiduals::WINDOW) {
                array_shift($residuals);
            }
        }

        return $history;
    }

    public function count(): int
    {
        return count($this->solved);
    }
}
