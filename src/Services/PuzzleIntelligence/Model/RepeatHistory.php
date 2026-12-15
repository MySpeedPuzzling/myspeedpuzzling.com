<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Model;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\CursorRows;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerRepeatTerms;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleRepeatTerms;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RepeatResiduals;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\StatisticalInputsSql;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;
use SpeedPuzzling\Web\Value\PiecesGroup;
use SpeedPuzzling\Web\Value\RepeatCorrectionInputs;
use SpeedPuzzling\Web\Value\RepeatRefinementInputs;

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
    /** @var list<int> v9 (RepeatCorrectionInputs, load(withVolumes: true)): the player's solo solves of any puzzle before this one (the same rule) */
    public array $soloSolves = [];
    /** @var list<int> v9: the pair / team results the player was a member of before this one (not suspicious, with seconds) */
    public array $groupSolves = [];
    /** @var list<int> v9: the puzzle's brand - an index into $brands, -1 = none (no brand, or the puzzle is secret now) */
    public array $brand = [];
    /** @var list<string> */
    public array $brands = [];
    /** @var list<float> v10 (PlayerRepeatTerms, load(withVolumes: true)): the player's recent miss before this repeat */
    public array $bias = [];
    /** @var list<float> v10: the player's miss after long breaks before this repeat */
    public array $longMiss = [];
    /** @var list<float> v11 (PuzzleRepeatTerms, load(withVolumes: true)): the mean ln of the player's last 3 times on the puzzle */
    public array $recentLog = [];
    /** @var list<null|float> v11: days between the player's last two solves of the puzzle before this one (null = only one) */
    public array $previousGap = [];
    /** @var list<float> v11: how other players' repeats of the puzzle came out before this one */
    public array $puzzleMiss = [];
    /** @var list<float> days from the player's first to their last solve of the puzzle before this one (the evaluation's slice) */
    public array $span = [];

    /**
     * @param float $from only repeats solved from then on are kept (the spread before them still comes from the whole history)
     * @param bool $withVolumes also v9's inputs (RepeatCorrectionInputs): the player's solo and pair / team solves before
     *                          each repeat and the puzzle's brand (the candidate's fit and the evaluation; the statistical
     *                          fit reads none of them)
     * @param null|DateTimeImmutable $now the real present - a puzzle secret now has no brand (StatisticalInputsSql::NOT_SECRET)
     */
    public static function load(Connection $connection, float $from, bool $withVolumes = false, null|DateTimeImmutable $now = null): self
    {
        $history = new self();
        // v9: every pair / team result of each member, by its moment - binary-searched per repeat below (a player's
        // solves "before" = a smaller moment, StatisticalInputsSql::repeatVolumeColumns()' rule)
        $groupMoments = $withVolumes ? self::groupMoments($connection) : [];
        $brandIndex = [];

        // The previous solve comes from every solo time a personal prediction counts (not suspicious, not unboxed) - the
        // rows themselves are the same as without it
        // Through a cursor: every solo time with a personal prediction (the whole history), ~40 MB in the client library otherwise
        // The stored centre of a repeat: the statistical model's, whichever model was shown (RepeatResiduals::storedPersonalSql())
        $stored = RepeatResiduals::storedPersonalSql('pst');
        $brand = $withVolumes ? 'CASE WHEN ' . StatisticalInputsSql::NOT_SECRET . ' THEN p.manufacturer_id END' : 'NULL';
        // RANK: the solves strictly before in (solved, tracked) - a tie is not before it (the live rule); only for v9
        $soloSolves = $withVolumes
            ? 'RANK() OVER (PARTITION BY pst.player_id ORDER BY COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at) - 1'
            : '0';
        // v11's own-times terms (PuzzleRepeatTerms): over the same previous solves as the LAG
        $ownTimes = $withVolumes
            ? 'AVG(LN(GREATEST(pst.seconds_to_solve, 1)::double precision)) OVER (own_puzzle ROWS BETWEEN ' . PuzzleRepeatTerms::RECENT . ' PRECEDING AND 1 PRECEDING) AS recent_log,
                    EXTRACT(EPOCH FROM LAG(COALESCE(pst.finished_at, pst.tracked_at), 2) OVER own_puzzle) AS second_last_ts,
                    EXTRACT(EPOCH FROM FIRST_VALUE(COALESCE(pst.finished_at, pst.tracked_at)) OVER own_puzzle) AS first_solved_ts'
            : 'NULL AS recent_log, NULL AS second_last_ts, NULL AS first_solved_ts';
        $rows = CursorRows::iterate($connection, "
            SELECT recent_log, second_last_ts, first_solved_ts, player_id, puzzle_id, pieces_count, seconds_to_solve, predicted_seconds, solved_ts, tracked_ts, previous_solved_ts, previous_solves, solo_solves, brand_id
            FROM (
                SELECT pst.player_id, pst.puzzle_id, p.pieces_count, EXTRACT(EPOCH FROM pst.tracked_at) AS tracked_ts, pst.seconds_to_solve, {$stored} AS predicted_seconds, pst.predictable, pst.prediction_method,
                    {$brand} AS brand_id,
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
                    ) - 1 AS previous_solves,
                    {$soloSolves} AS solo_solves,
                    {$ownTimes}
                FROM puzzle_solving_time pst
                JOIN puzzle p ON p.id = pst.puzzle_id
                WHERE pst.puzzling_type = 'solo'
                    AND pst.player_id IS NOT NULL
                    AND pst.suspicious = false
                    AND pst.unboxed = false
                    AND pst.seconds_to_solve IS NOT NULL
                WINDOW own_puzzle AS (PARTITION BY pst.player_id, pst.puzzle_id ORDER BY COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at, pst.id)
            ) solo
            WHERE seconds_to_solve > 0
                AND predictable = true
                AND prediction_method = 'personal'
                AND predicted_seconds > 0
            ORDER BY player_id, solve_moment, tracked_at, id
        ", $withVolumes ? ['now' => ($now ?? throw new \LogicException('v9\'s inputs need the present (the brand of a secret puzzle)'))->format('Y-m-d H:i:s')] : []);

        $player = null;
        $residuals = [];
        $terms = new PlayerRepeatTerms();
        // v11: every repeat residual there is (also before $from), by its puzzle and player - and where the kept rows are
        $puzzleIndex = [];
        $playerIndex = -1;
        [$allPuzzle, $allPlayer, $allSolved, $allTracked, $allResidual, $keptRows] = [[], [], [], [], [], []];

        foreach ($rows as $row) {
            /** @var array{player_id: string, puzzle_id: string, pieces_count: int|string, seconds_to_solve: int|string, predicted_seconds: int|string, solved_ts: float|int|string, tracked_ts: float|int|string, previous_solved_ts: null|float|int|string, previous_solves: int|string, solo_solves: int|string, brand_id: null|string, recent_log: null|float|string, second_last_ts: null|float|int|string, first_solved_ts: null|float|int|string} $row */
            if ($row['player_id'] !== $player) {
                $player = $row['player_id'];
                $playerIndex++;
                $residuals = [];
                $terms = new PlayerRepeatTerms();
            }

            $seconds = (int) $row['seconds_to_solve'];
            $predicted = (int) $row['predicted_seconds'];
            $solved = (float) $row['solved_ts'];
            $tracked = (float) $row['tracked_ts'];
            $previousSolved = $row['previous_solved_ts'] !== null ? (float) $row['previous_solved_ts'] : null;
            // v10's player terms strictly before this repeat (the live and the reconstruction's tie rule)
            [$bias, $longMiss] = $withVolumes ? $terms->before($solved, $tracked) : [0.0, 0.0];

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

                if ($withVolumes) {
                    $history->bias[] = $bias;
                    $history->longMiss[] = $longMiss;
                    $history->recentLog[] = (float) $row['recent_log'];
                    $history->previousGap[] = $row['second_last_ts'] !== null && $previousSolved !== null ? ($previousSolved - (float) $row['second_last_ts']) / 86400 : null;
                    $history->span[] = $previousSolved !== null && $row['first_solved_ts'] !== null ? ($previousSolved - (float) $row['first_solved_ts']) / 86400 : 0.0;
                    $keptRows[] = count($allPuzzle);
                    $history->soloSolves[] = (int) $row['solo_solves'];
                    $history->groupSolves[] = self::countBefore($groupMoments[$row['player_id']] ?? [], $solved);
                    $brandId = $row['brand_id'];

                    if ($brandId === null) {
                        $history->brand[] = -1;
                    } else {
                        if (!isset($brandIndex[$brandId])) {
                            $brandIndex[$brandId] = count($history->brands);
                            $history->brands[] = $brandId;
                        }

                        $history->brand[] = $brandIndex[$brandId];
                    }
                }
            }

            $residuals[] = RepeatResiduals::residual($seconds, $predicted);

            if ($withVolumes) {
                $terms->add($solved, $tracked, $seconds, $predicted, $previousSolved);
                $puzzleIndex[$row['puzzle_id']] ??= count($puzzleIndex);
                $allPuzzle[] = $puzzleIndex[$row['puzzle_id']];
                $allPlayer[] = $playerIndex;
                $allSolved[] = $solved;
                $allTracked[] = $tracked;
                $allResidual[] = PlayerRepeatTerms::clipped($seconds, $predicted);
            }

            if (count($residuals) > RepeatResiduals::WINDOW) {
                array_shift($residuals);
            }
        }

        if ($withVolumes) {
            $miss = PuzzleRepeatTerms::beforeEveryRepeat($allPuzzle, $allPlayer, $allSolved, $allTracked, $allResidual);

            foreach ($keptRows as $kept) {
                $history->puzzleMiss[] = $miss[$kept];
            }
        }

        return $history;
    }

    public function count(): int
    {
        return count($this->solved);
    }

    /**
     * Whether load() read v9's inputs.
     */
    public function hasVolumes(): bool
    {
        return count($this->soloSolves) === count($this->solved) && $this->solved !== [];
    }

    /**
     * v9's inputs of the repeat at $r (load(withVolumes: true)).
     */
    public function correctionInputs(int $r): RepeatCorrectionInputs
    {
        $brand = $this->brand[$r] ?? -1;

        return new RepeatCorrectionInputs(
            $this->previousSolves[$r],
            $this->gapDays[$r],
            $this->soloSolves[$r] ?? 0,
            $this->groupSolves[$r] ?? 0,
            $brand >= 0 ? $this->brands[$brand] : null,
            $this->spread[$r],
            $this->group[$r],
            $this->bias[$r] ?? 0.0,
            $this->longMiss[$r] ?? 0.0,
        );
    }

    /**
     * v11's inputs of the repeat at $r (load(withVolumes: true)).
     */
    public function refinementInputs(int $r): RepeatRefinementInputs
    {
        return new RepeatRefinementInputs(
            $this->recentLog[$r] ?? 0.0,
            $this->previousGap[$r] ?? null,
            $this->puzzleMiss[$r] ?? 0.0,
            $this->gapDays[$r],
            $this->pieces[$r],
            $this->spread[$r],
            $this->group[$r],
        );
    }

    /**
     * How many of the sorted moments lie strictly before $moment.
     *
     * @param list<float> $moments ascending
     */
    public static function countBefore(array $moments, float $moment): int
    {
        [$low, $high] = [0, count($moments)];

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);

            if ($moments[$middle] < $moment) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    /**
     * Every member's pair / team results (not suspicious, with seconds), by their moments ascending - the member being the
     * one who added it or anybody of its puzzlers with an account (StatisticalInputsSql::repeatVolumeColumns()' rule).
     *
     * @return array<string, list<float>>
     */
    private static function groupMoments(Connection $connection): array
    {
        $moments = [];
        $rows = CursorRows::iterate($connection, "
            SELECT member.player_id, EXTRACT(EPOCH FROM COALESCE(pst.finished_at, pst.tracked_at)) AS solved_ts
            FROM puzzle_solving_time pst
            CROSS JOIN LATERAL (
                SELECT pst.player_id
                UNION
                SELECT CAST(puzzler.value ->> 'player_id' AS uuid)
                FROM jsonb_array_elements(CASE WHEN pst.team IS NOT NULL THEN COALESCE(pst.team::jsonb -> 'puzzlers', '[]'::jsonb) ELSE '[]'::jsonb END) AS puzzler
            ) member
            WHERE pst.puzzling_type <> 'solo'
                AND pst.suspicious = false
                AND pst.seconds_to_solve IS NOT NULL
                AND member.player_id IS NOT NULL
            ORDER BY member.player_id, solved_ts
        ");

        foreach ($rows as $row) {
            /** @var array{player_id: string, solved_ts: float|int|string} $row */
            $moments[$row['player_id']][] = (float) $row['solved_ts'];
        }

        return $moments;
    }
}
