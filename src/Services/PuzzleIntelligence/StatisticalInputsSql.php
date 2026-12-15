<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use SpeedPuzzling\Web\Services\PuzzleIntelligence\Prior\PriorContext;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Value\CandidateEvidence;
use SpeedPuzzling\Web\Value\CandidateModelParameters;
use SpeedPuzzling\Web\Value\ImagePriorInput;
use SpeedPuzzling\Web\Value\PictureFactors;
use SpeedPuzzling\Web\Value\PictureLookalikes;
use SpeedPuzzling\Web\Value\PiecesGroup;
use SpeedPuzzling\Web\Value\PredictionModelParameters;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use SpeedPuzzling\Web\Value\StatisticalPredictionInputs;
use SpeedPuzzling\Web\Value\TasteState;

/**
 * The live tables' side of a statistical prediction, written once for every statement that reads it -
 * GetPlayerPrediction (one puzzle), GetPlayerPredictions (many) and the Puzzle Picker's pre-LIMIT filter, which
 * mirrors TimePredictionCalculator::statistical()'s centre in SQL (centreSql(), pinned equal by
 * GetPuzzlePickerSuggestionsTest). Rows are hydrated by hydrate().
 *
 * Expects `p` = puzzle and the parameters :playerId and :now (the clock's present as 'Y-m-d H:i:s', NOT_SECRET); the
 * pair's latest pace-history row (drift, spread) comes from `own` and the 500-piece one from `five`, which the
 * statement joins itself (a LATERAL for one puzzle, a DISTINCT ON relation for many: lateralPaceJoins() / ownPaceCte()).
 */
final class StatisticalInputsSql
{
    public const string COLUMNS = '
        p.id AS puzzle_id,
        p.pieces_count,
        p.manufacturer_id,
        pb.baseline_seconds,
        pb.baseline_type,
        pb.qualifying_solves_count,
        pb500.baseline_seconds AS pace500_seconds,
        own.drift AS own_drift,
        own.spread AS own_spread,
        five.drift AS drift500,
        five.spread AS spread500,
        pd.sample_size,
        pd.sum_log_indices,
        pd.difficulty_score,
        dpp.sum_log_indices AS prior_fit_sum_log,
        dpp.index_count AS prior_fit_count,
        g.sum_log_indices AS group_sum_log,
        g.index_count AS group_index_count
    ';

    public const string JOINS = "
        LEFT JOIN player_baseline pb ON pb.player_id = :playerId AND pb.pieces_count = p.pieces_count
        LEFT JOIN player_baseline pb500 ON pb500.player_id = :playerId AND pb500.pieces_count = 500 AND pb500.baseline_type = 'direct'
        LEFT JOIN puzzle_difficulty pd ON pd.puzzle_id = p.id
        LEFT JOIN difficulty_prior_group g ON g.manufacturer_id = p.manufacturer_id AND g.pieces_count = p.pieces_count AND " . self::NOT_SECRET . "
        LEFT JOIN difficulty_prior_puzzle dpp ON dpp.puzzle_id = p.id
    ";

    /**
     * A secret puzzle (hide_until / hide_image_until in the future) has no prior and is no training row of one
     * (Insights plan principle: never leak secret puzzles) - the condition on `p` every prior join carries. Expects
     * :now = the clock's present ('Y-m-d H:i:s') - the real present also for a reconstruction as of an earlier solve:
     * a puzzle secret today must not leak into any prediction computed today.
     */
    public const string NOT_SECRET = '(p.hide_until IS NULL OR p.hide_until <= CAST(:now AS timestamp)) AND (p.hide_image_until IS NULL OR p.hide_image_until <= CAST(:now AS timestamp))';

    /**
     * The puzzle's image estimate for the side-by-side `image` / `blend` predictors (ImagePriorInput::fromRow()) -
     * with imageEstimateJoins(); never part of COLUMNS: the statistical predictor does not use it.
     */
    public const string IMAGE_ESTIMATE_COLUMNS = "
        img.log_difficulty AS image_log,
        img.log_p10 AS image_log_p10,
        img.log_p90 AS image_log_p90,
        img.model AS image_model,
        img.model_version AS image_model_version,
        img.log_p25 AS image_log_p25,
        img.log_p75 AS image_log_p75,
        img.pixels_per_piece AS image_pixels_per_piece,
        img.crop_trust AS image_crop_trust,
        art.result->>'kind' AS image_artwork_kind
    ";

    /**
     * The candidate model's (v4, never shown) inputs of the puzzle and the player - only on the candidate's own statement
     * (GetCandidatePrediction), never on a shown reader: its evidence (candidate_puzzle_evidence), its brand prior
     * (candidate_puzzle_prior, none for a secret puzzle) and the player's qualifying first attempts so far (one per puzzle -
     * custom_pst_intelligence). With CANDIDATE_JOINS; hydrateCandidate() reads them.
     */
    public const string CANDIDATE_COLUMNS = self::CANDIDATE_PUZZLE_COLUMNS . ',' . self::CANDIDATE_FIRST_TRIES_COLUMN;

    /** The puzzle's part of CANDIDATE_COLUMNS (with CANDIDATE_JOINS) - a column set per puzzle on a bulk statement */
    public const string CANDIDATE_PUZZLE_COLUMNS = "
        ce.index_count AS candidate_index_count,
        ce.weight_sum AS candidate_weight_sum,
        ce.weighted_log_sum AS candidate_weighted_log_sum,
        ce.log_sum AS candidate_log_sum,
        ce.log_square_sum AS candidate_log_square_sum,
        ce.noise_sum AS candidate_noise_sum,
        CASE WHEN " . self::NOT_SECRET . " THEN cpp.brand_prior_log END AS candidate_prior_log,
        CASE WHEN " . self::NOT_SECRET . " THEN p.manufacturer_id END AS repeat_brand_id
    ";

    /** The player's part of CANDIDATE_COLUMNS - no reference to the puzzle: once on a bulk statement's player row */
    public const string CANDIDATE_FIRST_TRIES_COLUMN = "
        (
            SELECT count(DISTINCT own_first.puzzle_id)
            FROM puzzle_solving_time own_first
            WHERE own_first.player_id = :playerId
                AND own_first.puzzling_type = 'solo'
                AND own_first.suspicious = false
                AND own_first.unboxed = false
                AND own_first.seconds_to_solve IS NOT NULL
        ) AS candidate_first_tries
    ";

    /**
     * The taste factor's inputs (v5), only on the candidate's own statement with imageEstimateJoins(): the player's latest
     * taste state (candidate_player_taste - the primary key's order, one index step) and the picture factors of the
     * puzzle's current picture (its kind is IMAGE_ESTIMATE_COLUMNS' image_artwork_kind); v6: the picture's look-alike
     * numbers (needs PictureLookalikes::JOINS). hydrateCandidateTaste() reads them.
     */
    public const string CANDIDATE_TASTE_COLUMNS = self::CANDIDATE_PICTURE_COLUMNS . ',' . self::CANDIDATE_TASTE_STATE_COLUMN;

    /** The puzzle's part of CANDIDATE_TASTE_COLUMNS: its current picture's factors and look-alike numbers */
    public const string CANDIDATE_PICTURE_COLUMNS = '
        CAST(img.picture_factors AS text) AS candidate_picture_factors,
        img.picture_factors_version AS candidate_picture_factors_version,
        ' . PictureLookalikes::COLUMNS . '
    ';

    /** The player's part of CANDIDATE_TASTE_COLUMNS: their latest taste state - no reference to the puzzle */
    public const string CANDIDATE_TASTE_STATE_COLUMN = '
        (
            SELECT CAST(taste.state AS text)
            FROM candidate_player_taste taste
            WHERE taste.player_id = :playerId
            ORDER BY taste.valid_from DESC, taste.valid_from_tracked_at DESC
            LIMIT 1
        ) AS candidate_taste_state
    ';

    /** The keys of candidatePlayerColumns() */
    public const array CANDIDATE_PLAYER_KEYS = ['candidate_first_tries', 'candidate_taste_state', 'candidate_pace_rows'];

    /** The keys of repeatVolumeColumns() - with candidatePlayerColumns(withRepeatVolumes: true) also on the player row */
    public const array REPEAT_VOLUME_KEYS = ['repeat_solo_solves', 'repeat_group_solves'];

    /** The key of repeatLongMissColumn() - with candidatePlayerColumns(withLongMiss: true) also on the player row (v10) */
    public const string REPEAT_LONG_MISS_KEY = 'repeat_long_pairs';

    /**
     * v9's player inputs (RepeatCorrectionInputs, README "Candidate v9"): the player's solo solves (solo, not suspicious,
     * not unboxed, with seconds - the personal prediction's rule) and the pair / team results they were a member of (the
     * one who added it or one of its puzzlers - custom_pst_team_puzzlers_gin; not suspicious, with seconds) - only on a
     * statement whose reader shows v9 or stores its row, never on the others. Expects :playerId; $excludeTime =
     * :excludeTimeId is not counted, $before = only solves before (:solvedAt, :trackedAt) - the add's / the recap's
     * moment. The same rows RepeatHistory counts for the daily fit (strictly before the solve).
     */
    public static function repeatVolumeColumns(bool $excludeTime = false, bool $before = false): string
    {
        $exclude = $excludeTime ? 'AND vol.id != :excludeTimeId' : '';
        $soloBefore = $before ? 'AND (COALESCE(vol.finished_at, vol.tracked_at), vol.tracked_at) < (CAST(:solvedAt AS timestamp), CAST(:trackedAt AS timestamp))' : '';
        $groupBefore = $before ? 'AND COALESCE(vol.finished_at, vol.tracked_at) < CAST(:solvedAt AS timestamp)' : '';

        return "
            (
                SELECT count(*)
                FROM puzzle_solving_time vol
                WHERE vol.player_id = :playerId
                    AND vol.puzzling_type = 'solo'
                    AND vol.suspicious = false
                    AND vol.unboxed = false
                    AND vol.seconds_to_solve IS NOT NULL
                    {$exclude}
                    {$soloBefore}
            ) AS repeat_solo_solves,
            (
                SELECT count(*)
                FROM puzzle_solving_time vol
                WHERE vol.puzzling_type <> 'solo'
                    AND vol.suspicious = false
                    AND vol.seconds_to_solve IS NOT NULL
                    AND (vol.player_id = :playerId OR (vol.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID))))
                    {$exclude}
                    {$groupBefore}
            ) AS repeat_group_solves
        ";
    }

    /**
     * v10's long-break residuals (PlayerRepeatTerms, README "Candidate v10"): [seconds, stored centre] of every repeat of
     * the player that came PlayerRepeatTerms::LONG_BREAK_DAYS or more after their previous solve of that puzzle, oldest
     * first (json, NULL = none) - PlayerRepeatTerms::longMissFromJson() turns it into the term. The gap first: LAG over
     * every qualifying solo solve (not suspicious, not unboxed, with seconds - RepeatHistory's LAG), then only the long
     * ones look up their stored centre (RepeatResiduals::storedPersonalSql(), RepeatResiduals' rows). Expects :playerId;
     * $excludeTime and $before exactly like repeatVolumeColumns(). Only on a statement of a v10 reader.
     */
    public static function repeatLongMissColumn(bool $excludeTime = false, bool $before = false): string
    {
        $exclude = $excludeTime ? 'AND lm.id != :excludeTimeId' : '';
        $beforeCondition = $before ? 'AND (COALESCE(lm.finished_at, lm.tracked_at), lm.tracked_at) < (CAST(:solvedAt AS timestamp), CAST(:trackedAt AS timestamp))' : '';
        $stored = RepeatResiduals::storedPersonalSql('lg');
        $longBreakSeconds = PlayerRepeatTerms::LONG_BREAK_DAYS * 86400;

        return "
            (
                SELECT json_agg(json_build_array(lr.seconds_to_solve, lr.predicted_seconds) ORDER BY lr.solved_at, lr.tracked_at, lr.id)
                FROM (
                    SELECT lg.id, lg.seconds_to_solve, lg.solved_at, lg.tracked_at, {$stored} AS predicted_seconds
                    FROM (
                        SELECT lm.*, COALESCE(lm.finished_at, lm.tracked_at) AS solved_at,
                            LAG(COALESCE(lm.finished_at, lm.tracked_at)) OVER (
                                PARTITION BY lm.puzzle_id
                                ORDER BY COALESCE(lm.finished_at, lm.tracked_at), lm.tracked_at, lm.id
                            ) AS previous_solved_at
                        FROM puzzle_solving_time lm
                        WHERE lm.player_id = :playerId
                            AND lm.puzzling_type = 'solo'
                            AND lm.suspicious = false
                            AND lm.unboxed = false
                            AND lm.seconds_to_solve IS NOT NULL
                            {$exclude}
                            {$beforeCondition}
                    ) lg
                    WHERE lg.previous_solved_at IS NOT NULL
                        AND EXTRACT(EPOCH FROM lg.solved_at) - EXTRACT(EPOCH FROM lg.previous_solved_at) >= {$longBreakSeconds}
                        AND lg.seconds_to_solve > 0
                        AND lg.predictable = true
                        AND lg.prediction_method = 'personal'
                ) lr
                WHERE lr.predicted_seconds > 0
            ) AS " . self::REPEAT_LONG_MISS_KEY . "
        ";
    }

    public const string CANDIDATE_JOINS = '
        LEFT JOIN candidate_puzzle_evidence ce ON ce.puzzle_id = p.id
        LEFT JOIN candidate_puzzle_prior cpp ON cpp.puzzle_id = p.id
    ';

    /**
     * The size curve's inputs (SizeCurve::pace()), live: the player's latest direct pace row at every piece count (v7: with
     * the latest difficulty-adjusted offset of the pair - candidate_pace_offset, one primary-key step per row), and -
     * only while they have no pace row at the puzzle's piece count (with one the curve never reads them) - their first
     * tries there, at most 5 (hydrateCandidatePace() uses them below 5), with what each puzzle's difficulty is now (its
     * candidate evidence, brand prior and current picture's estimate): two JSON arrays, both by the player's own index
     * (a handful of rows). Expects `p`, :playerId and :now.
     */
    public static function candidatePaceColumns(): string
    {
        return self::candidatePaceRowsColumn() . ',' . self::candidateFewColumn();
    }

    /**
     * The player's part of candidatePaceColumns(): their latest direct pace row at every piece count with its offset - no
     * reference to the puzzle (once on a bulk statement's player row). Expects :playerId.
     */
    public static function candidatePaceRowsColumn(): string
    {
        return '
            (
                SELECT json_agg(json_build_array(latest.pieces_count, latest.baseline_seconds, latest.drift, latest.spread, latest.qualifying_count,
                    (
                        SELECT o.pace_offset
                        FROM candidate_pace_offset o
                        WHERE o.player_id = :playerId AND o.pieces_count = latest.pieces_count
                        ORDER BY o.valid_from DESC, o.valid_from_tracked_at DESC
                        LIMIT 1
                    )))
                FROM (
                    SELECT DISTINCT ON (h.pieces_count) h.pieces_count, h.baseline_seconds, h.drift, h.spread, h.qualifying_count
                    FROM player_pace_history h
                    WHERE h.player_id = :playerId
                    ORDER BY h.pieces_count, h.valid_from DESC, h.valid_from_tracked_at DESC, h.qualifying_count DESC
                ) latest
            ) AS candidate_pace_rows
        ';
    }

    /**
     * The player's columns of every candidate statement - first tries, taste state, pace rows: no reference to the
     * puzzle, so a bulk statement carries them once (on its player row) and copies them onto each puzzle's row before
     * the hydration (withPlayerColumns()). Expects :playerId.
     */
    public static function candidatePlayerColumns(bool $withRepeatVolumes = false, bool $withLongMiss = false): string
    {
        return self::CANDIDATE_FIRST_TRIES_COLUMN . ',' . self::CANDIDATE_TASTE_STATE_COLUMN . ',' . self::candidatePaceRowsColumn()
            . ($withRepeatVolumes ? ',' . self::repeatVolumeColumns() : '')
            . ($withRepeatVolumes && $withLongMiss ? ',' . self::repeatLongMissColumn() : '');
    }

    /**
     * The player row's repeat keys asked for (candidatePlayerColumns()): v9's volumes, with $withLongMiss also v10's.
     *
     * @return list<string>
     */
    public static function repeatPlayerKeys(bool $withRepeatVolumes, bool $withLongMiss): array
    {
        return [...($withRepeatVolumes ? self::REPEAT_VOLUME_KEYS : []), ...($withRepeatVolumes && $withLongMiss ? [self::REPEAT_LONG_MISS_KEY] : [])];
    }

    /**
     * A puzzle's row of a bulk statement with the player's candidate columns (candidatePlayerColumns()) of its player row.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $player
     * @return array<string, mixed>
     */
    public static function withPlayerColumns(array $row, array $player): array
    {
        foreach (self::CANDIDATE_PLAYER_KEYS as $key) {
            $row[$key] = $player[$key] ?? null;
        }

        foreach ([...self::REPEAT_VOLUME_KEYS, self::REPEAT_LONG_MISS_KEY] as $key) {
            if (array_key_exists($key, $player)) {
                $row[$key] = $player[$key];
            }
        }

        return $row;
    }

    /**
     * The candidate's inputs of a row carrying every candidate column (the one-puzzle statement, or a bulk row
     * withPlayerColumns()): the statistical inputs, the image estimate, the evidence and brand prior, the size curve's
     * pace rows and own first tries, the taste state and the picture - GetCandidatePrediction's hydration.
     *
     * @param array<string, mixed> $row
     */
    public static function hydrateCandidateInputs(array $row, CandidateModelParameters $parameters): StatisticalPredictionInputs
    {
        $inputs = self::hydrateCandidatePace($row, self::hydrateCandidate($row, self::hydrate($row)->withImageEstimate(ImagePriorInput::fromRow($row))), $parameters);

        return self::hydrateCandidateTaste($row, $inputs, $parameters);
    }

    /**
     * The size's part of candidatePaceColumns(): the player's first tries at `p.pieces_count` (at most 5), only while they
     * have no pace row there. Expects `p` (with pieces_count), :playerId and :now.
     */
    public static function candidateFewColumn(): string
    {
        return "
            (
                SELECT json_agg(" . self::fewElement() . " ORDER BY few.puzzle_id)
                FROM (
                    SELECT DISTINCT ON (own_first.puzzle_id) own_first.puzzle_id, own_first.seconds_to_solve
                    FROM puzzle_solving_time own_first
                    JOIN puzzle own_puzzle ON own_puzzle.id = own_first.puzzle_id
                    WHERE own_first.player_id = :playerId
                        AND own_first.puzzling_type = 'solo'
                        AND own_first.suspicious = false
                        AND own_first.unboxed = false
                        AND own_first.seconds_to_solve IS NOT NULL
                        AND own_puzzle.pieces_count = p.pieces_count
                        AND NOT EXISTS (SELECT 1 FROM player_pace_history own_row WHERE own_row.player_id = :playerId AND own_row.pieces_count = p.pieces_count)
                    ORDER BY own_first.puzzle_id, own_first.first_attempt DESC, COALESCE(own_first.finished_at, own_first.tracked_at), own_first.tracked_at, own_first.id
                    LIMIT " . PlayerBaselineCalculator::MINIMUM_SOLVE_COUNT . "
                ) few
                " . self::fewJoins() . "
            ) AS candidate_few
        ";
    }

    /**
     * candidateFewColumn() for every piece count at once (a CTE `few_by_size`: pieces_count, few) - the Puzzle Picker's
     * pace table (GetPlayerPredictions::candidatePaces()): the same first tries in the same order, a piece count with 5 or
     * more of them left out (the size curve reads them only below 5, hydrateCandidatePace()). Also the shown v7's bulk
     * statements' (GetPlayerPredictions, GetPersonalEstimates): one pass over the player's solves instead of a subquery
     * per listed puzzle. The puzzle's piece count by one primary-key step per solve (a LATERAL, not a join: joined, the
     * planner hashed the whole catalogue for a player's few hundred solves - 17 ms vs ~2). Expects :playerId, :now.
     */
    public static function candidateFewBySizeCte(): string
    {
        return '
            few_by_size AS (
                SELECT few.pieces_count, json_agg(' . self::fewElement() . ' ORDER BY few.puzzle_id) AS few
                FROM (
                    SELECT DISTINCT ON (own_first.puzzle_id) own_first.puzzle_id, own_puzzle.pieces_count, own_first.seconds_to_solve
                    FROM puzzle_solving_time own_first
                    CROSS JOIN LATERAL (SELECT sized.pieces_count FROM puzzle sized WHERE sized.id = own_first.puzzle_id OFFSET 0) own_puzzle
                    WHERE own_first.player_id = :playerId
                        AND own_first.puzzling_type = \'solo\'
                        AND own_first.suspicious = false
                        AND own_first.unboxed = false
                        AND own_first.seconds_to_solve IS NOT NULL
                        AND NOT EXISTS (SELECT 1 FROM player_pace_history own_row WHERE own_row.player_id = :playerId AND own_row.pieces_count = own_puzzle.pieces_count)
                    ORDER BY own_first.puzzle_id, own_first.first_attempt DESC, COALESCE(own_first.finished_at, own_first.tracked_at), own_first.tracked_at, own_first.id
                ) few
                ' . self::fewJoins() . '
                GROUP BY few.pieces_count
                HAVING count(*) < ' . PlayerBaselineCalculator::MINIMUM_SOLVE_COUNT . '
            )
        ';
    }

    /**
     * One own first try of the size curve's (hydrateCandidatePace()): its seconds, its puzzle's evidence, brand prior (none
     * for a secret puzzle) and estimate now.
     */
    private static function fewElement(): string
    {
        return 'json_build_array(few.seconds_to_solve, few_evidence.index_count, few_evidence.weight_sum, few_evidence.weighted_log_sum,
                    CASE WHEN ' . self::fewNotSecret() . ' THEN few_prior.brand_prior_log END, few_estimate.log_difficulty)';
    }

    private static function fewNotSecret(): string
    {
        return str_replace(['p.hide_until', 'p.hide_image_until'], ['few_puzzle.hide_until', 'few_puzzle.hide_image_until'], self::NOT_SECRET);
    }

    private static function fewJoins(): string
    {
        $notSecret = self::fewNotSecret();
        $fingerprint = PuzzleImageFingerprint::sql('few_puzzle.image');

        return "
                JOIN puzzle few_puzzle ON few_puzzle.id = few.puzzle_id
                LEFT JOIN candidate_puzzle_evidence few_evidence ON few_evidence.puzzle_id = few.puzzle_id
                LEFT JOIN candidate_puzzle_prior few_prior ON few_prior.puzzle_id = few.puzzle_id
                LEFT JOIN puzzle_difficulty_estimate few_estimate ON few_estimate.puzzle_id = few.puzzle_id AND few_estimate.image_fingerprint = {$fingerprint} AND {$notSecret}
        ";
    }

    /**
     * The inputs with the size curve's inputs of the row (candidatePaceColumns()); the own first tries only while the
     * player has fewer than 5 there, each puzzle's log difficulty its candidate posterior now.
     *
     * @param array<string, mixed> $row
     */
    public static function hydrateCandidatePace(array $row, StatisticalPredictionInputs $inputs, CandidateModelParameters $parameters): StatisticalPredictionInputs
    {
        $rows = [];

        $adjusted = $parameters->features()->on('adjusted_pace');

        foreach (self::jsonList($row['candidate_pace_rows'] ?? null) as $paceRow) {
            if (is_array($paceRow) && count($paceRow) >= 5 && is_numeric($paceRow[0]) && is_numeric($paceRow[1]) && is_numeric($paceRow[4])) {
                $rows[] = [
                    (int) $paceRow[0],
                    (int) $paceRow[1],
                    // v7: the difficulty-adjusted pace's offset rides on the drift (candidate_pace_offset, AdjustedPace)
                    (is_numeric($paceRow[2]) ? (float) $paceRow[2] : 0.0) + ($adjusted && is_numeric($paceRow[5] ?? null) ? (float) $paceRow[5] : 0.0),
                    is_numeric($paceRow[3]) ? (float) $paceRow[3] : PredictionModelParameters::GLOBAL_SPREAD,
                    (int) $paceRow[4],
                ];
            }
        }

        $own = self::jsonList($row['candidate_few'] ?? null);
        $few = null;

        if ($own !== [] && count($own) < PlayerBaselineCalculator::MINIMUM_SOLVE_COUNT) {
            $count = 0;
            $sum = 0.0;

            foreach ($own as $first) {
                if (!is_array($first) || count($first) !== 6 || !is_numeric($first[0]) || (int) $first[0] <= 0) {
                    continue;
                }

                $evidence = is_numeric($first[1])
                    ? new CandidateEvidence((int) $first[1], is_numeric($first[2]) ? (float) $first[2] : 0.0, is_numeric($first[3]) ? (float) $first[3] : 0.0)
                    : CandidateEvidence::none();
                $sum += log((int) $first[0]) - CandidatePredictionCalculator::puzzleLogDifficulty(
                    $evidence,
                    is_numeric($first[5]) ? (float) $first[5] : null,
                    is_numeric($first[4]) ? (float) $first[4] : null,
                    $parameters,
                );
                $count++;
            }

            $few = $count > 0 ? [$count, $sum] : null;
        }

        return $inputs->withCandidatePace($rows, $few);
    }

    /**
     * @return list<mixed>
     */
    private static function jsonList(mixed $json): array
    {
        if (!is_string($json)) {
            return [];
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    /**
     * The inputs with the taste factor's columns of the row (CANDIDATE_TASTE_COLUMNS) - none while the fit has no taste
     * model (a state of another rank than the model's is not read).
     *
     * @param array<string, mixed> $row
     */
    public static function hydrateCandidateTaste(array $row, StatisticalPredictionInputs $inputs, CandidateModelParameters $parameters): StatisticalPredictionInputs
    {
        if ($parameters->taste === null && $parameters->pictureDispersion === null) {
            return $inputs;
        }

        return $inputs->withCandidateTaste(
            $parameters->taste !== null ? TasteState::fromJson($row['candidate_taste_state'] ?? null, count($parameters->taste->weights)) : null,
            PictureFactors::fromColumns($row['candidate_picture_factors'] ?? null, $row['candidate_picture_factors_version'] ?? null, $row['image_artwork_kind'] ?? null, PictureLookalikes::fromRow($row)),
        );
    }

    /**
     * The inputs with the candidate's columns of the row (CANDIDATE_COLUMNS).
     *
     * @param array<string, mixed> $row
     */
    public static function hydrateCandidate(array $row, StatisticalPredictionInputs $inputs): StatisticalPredictionInputs
    {
        $count = self::int($row['candidate_index_count'] ?? null) ?? 0;
        $evidence = $count > 0
            ? new CandidateEvidence(
                $count,
                self::float($row['candidate_weight_sum'] ?? null) ?? 0.0,
                self::float($row['candidate_weighted_log_sum'] ?? null) ?? 0.0,
                self::float($row['candidate_log_sum'] ?? null) ?? 0.0,
                self::float($row['candidate_log_square_sum'] ?? null) ?? 0.0,
                self::float($row['candidate_noise_sum'] ?? null) ?? 0.0,
            )
            : CandidateEvidence::none();

        return $inputs->withCandidate($evidence, self::float($row['candidate_prior_log'] ?? null), self::int($row['candidate_first_tries'] ?? null));
    }

    /**
     * The estimate of the puzzle's current picture (its fingerprint) and the `artwork` kind of that picture - none for
     * a secret puzzle or picture. $outOfFoldOnly for a reconstruction (PuzzleDifficultyEstimate::$outOfFold): the
     * pipeline pushes `outOfFold: false` only for a puzzle that had no label when the model was trained (the full model,
     * which never saw it either - image-pipeline.md §7), so it holds none of the puzzle's solves; the filter is the
     * conservative choice all the same - the flag is the only evidence the app has of what the model saw, and the next
     * derive re-pushes the puzzle out of fold once it is labelled. Expects `p` and :now.
     */
    public static function imageEstimateJoins(bool $outOfFoldOnly): string
    {
        $fingerprint = PuzzleImageFingerprint::sql('p.image');
        $outOfFold = $outOfFoldOnly ? 'AND img.out_of_fold = true' : '';

        return "
            LEFT JOIN puzzle_difficulty_estimate img ON img.puzzle_id = p.id AND img.image_fingerprint = {$fingerprint} {$outOfFold} AND " . self::NOT_SECRET . "
            LEFT JOIN puzzle_image_analysis art ON art.puzzle_id = img.puzzle_id AND art.analyzer = 'artwork' AND art.image_fingerprint = img.image_fingerprint
        ";
    }

    /**
     * imageEstimateJoins() for a statement over many puzzles (the shown v7's bulk readers): the estimate by one
     * primary-key step per puzzle (a LATERAL the planner cannot pull up - OFFSET 0), the same rows. Joined plainly, a list
     * of 200 puzzles was planned as a hash join over every estimate (~25 ms of a 60 ms statement on the production copy).
     */
    public static function imageEstimateLateralJoins(): string
    {
        $fingerprint = PuzzleImageFingerprint::sql('p.image');

        return "
            LEFT JOIN LATERAL (
                SELECT estimate.* FROM puzzle_difficulty_estimate estimate
                WHERE estimate.puzzle_id = p.id AND estimate.image_fingerprint = {$fingerprint} AND " . self::NOT_SECRET . '
                OFFSET 0
            ) img ON true
            LEFT JOIN puzzle_image_analysis art ON art.puzzle_id = img.puzzle_id AND art.analyzer = \'artwork\' AND art.image_fingerprint = img.image_fingerprint
        ';
    }

    /**
     * One puzzle: the latest row of the pair and of the 500-piece pair, one index step each.
     */
    public static function lateralPaceJoins(): string
    {
        return self::lateralPace('own', 'p.pieces_count') . self::lateralPace('five', '500');
    }

    /**
     * Many puzzles: the player's latest row per piece count, once ("own_pace", joined as `own` and `five`).
     */
    public static function ownPaceCte(): string
    {
        return '
            own_pace AS (
                SELECT DISTINCT ON (h.pieces_count) h.pieces_count, h.drift, h.spread
                FROM player_pace_history h
                WHERE h.player_id = :playerId
                ORDER BY h.pieces_count, h.valid_from DESC, h.valid_from_tracked_at DESC, h.qualifying_count DESC
            )
        ';
    }

    public static function ownPaceCteJoins(): string
    {
        return '
            LEFT JOIN own_pace own ON own.pieces_count = p.pieces_count
            LEFT JOIN own_pace five ON five.pieces_count = 500
        ';
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function hydrate(array $row): StatisticalPredictionInputs
    {
        $piecesCount = self::int($row['pieces_count']) ?? 0;

        return new StatisticalPredictionInputs(
            piecesCount: $piecesCount,
            ownBaselineSeconds: self::int($row['baseline_seconds'] ?? null),
            ownBaselineDirect: ($row['baseline_type'] ?? null) === 'direct',
            ownQualifyingCount: self::int($row['qualifying_solves_count'] ?? null) ?? 0,
            ownDrift: self::float($row['own_drift'] ?? null),
            ownSpread: self::float($row['own_spread'] ?? null),
            pace500Seconds: self::int($row['pace500_seconds'] ?? null),
            drift500: self::float($row['drift500'] ?? null),
            spread500: self::float($row['spread500'] ?? null),
            kIndices: self::int($row['sample_size'] ?? null) ?? 0,
            sumLogIndices: self::float($row['sum_log_indices'] ?? null),
            difficultyScore: self::float($row['difficulty_score'] ?? null),
            prior: new PriorContext(
                puzzleId: is_string($row['puzzle_id'] ?? null) ? $row['puzzle_id'] : '',
                piecesCount: $piecesCount,
                manufacturerId: is_string($row['manufacturer_id'] ?? null) ? $row['manufacturer_id'] : null,
                brandPiecesGroupSumLog: self::float($row['group_sum_log'] ?? null) ?? 0.0,
                brandPiecesGroupCount: self::int($row['group_index_count'] ?? null) ?? 0,
                brandPiecesOwnSumLog: self::float($row['prior_fit_sum_log'] ?? null) ?? 0.0,
                brandPiecesOwnCount: self::int($row['prior_fit_count'] ?? null) ?? 0,
            ),
        );
    }

    /**
     * TimePredictionCalculator::statistical()'s centre (rounded seconds) in SQL for a candidate list (the Puzzle
     * Picker), for a puzzle with at least one difficulty index (prior-only predictions are not shown on surfaces):
     * - CTEs (expect the `own_pace` CTE - ownPaceCte() -, :playerId and a WITH RECURSIVE): `piece_sizes` = the
     *   catalogue's piece counts by a skip scan of the puzzle.pieces_count index (one probe per size, never the table),
     *   `pace_five` = the player's direct 500-piece pace with its drift (one row or none), `player_pace` = pace × drift
     *   once per piece count instead of once per candidate (the 500 pace × (pieces ÷ 500)^alpha × its drift while a
     *   thin-size rule applies - own first attempts below the rule's -, else the own baseline × its drift) and
     *   `pace_by_size` = those as one array indexed by piece count;
     * - the joins: the pace by a subscript of that array per candidate (its subqueries are evaluated once - joining
     *   player_pace was planned as a nested loop over it for every candidate); the stored finished prior comes with
     *   `pd` (puzzle_difficulty.prior_log, the copy of difficulty_prior_puzzle.prior_log);
     * - the expression over them and `pd`: × the score (5+ indices) or × exp(shrunk log difficulty) (1-4), NULL where
     *   the calculator returns null. The same operations in the same order as the calculator - pinned equal by
     *   GetPuzzlePickerSuggestionsTest. The statistical predictor's prior reaches it through prior_log (the daily fit
     *   writes it); the blend's (the image estimate first) would come through blend_prior_log - not read here.
     *
     * @return array{0: string, 1: string, 2: string, 3: array<string, float|int>} the CTEs (with a trailing comma), the joins, the centre, the parameters
     */
    public static function centreSql(PredictionModelParameters $parameters): array
    {
        $params = ['centreTau' => $parameters->tau];
        $alphaCases = '';
        $maxCases = '';

        foreach ([PiecesGroup::UpTo300, PiecesGroup::Thousand, PiecesGroup::From1500, PiecesGroup::Odd] as $index => $group) {
            $rule = $parameters->thinSizeRule($group);

            if ($rule === null) {
                continue;
            }

            $condition = self::groupCondition($group, 'sizes.pieces_count');
            $alphaCases .= " WHEN {$condition} THEN CAST(:thinAlpha{$index} AS double precision)";
            $maxCases .= " WHEN {$condition} THEN CAST(:thinMax{$index} AS int)";
            $params["thinMax{$index}"] = $rule['max_own_solves'];
            $params["thinAlpha{$index}"] = $rule['alpha'];
        }

        $alpha = $alphaCases !== '' ? "CASE{$alphaCases} END" : 'NULL::double precision';
        $max = $maxCases !== '' ? "CASE{$maxCases} END" : 'NULL::int';
        $thin = "(rule.alpha IS NOT NULL AND pace_five.pace IS NOT NULL AND (CASE WHEN pb.baseline_type = 'direct' THEN pb.qualifying_solves_count ELSE 0 END) < rule.max_own)";

        $cte = "
            piece_sizes AS (
                SELECT min(pieces_count) AS pieces_count FROM puzzle
                UNION ALL
                SELECT (SELECT min(next.pieces_count) FROM puzzle next WHERE next.pieces_count > piece_sizes.pieces_count)
                FROM piece_sizes
                WHERE piece_sizes.pieces_count IS NOT NULL
            ),
            pace_five AS (
                SELECT pb.baseline_seconds::double precision AS pace, COALESCE(own.drift, 0) AS drift
                FROM player_baseline pb
                LEFT JOIN own_pace own ON own.pieces_count = 500
                WHERE pb.player_id = :playerId AND pb.pieces_count = 500 AND pb.baseline_type = 'direct' AND pb.baseline_seconds > 0
            ),
            player_pace AS (
                SELECT sizes.pieces_count, paced.value AS paced
                FROM piece_sizes sizes
                LEFT JOIN player_baseline pb ON pb.player_id = :playerId AND pb.pieces_count = sizes.pieces_count
                LEFT JOIN own_pace own ON own.pieces_count = sizes.pieces_count
                LEFT JOIN pace_five ON true
                CROSS JOIN LATERAL (SELECT {$alpha} AS alpha, {$max} AS max_own) rule
                CROSS JOIN LATERAL (SELECT CASE
                    WHEN {$thin} THEN pace_five.pace * power(sizes.pieces_count::double precision / 500.0::double precision, rule.alpha) * exp(pace_five.drift)
                    WHEN pb.baseline_seconds > 0 THEN pb.baseline_seconds::double precision * exp(CASE WHEN pb.baseline_type = 'direct' THEN COALESCE(own.drift, 0) ELSE 0 END)
                END AS value) paced
                WHERE sizes.pieces_count IS NOT NULL AND paced.value IS NOT NULL
            ),
            pace_by_size AS (
                -- One row: the paces in one array indexed by piece count (from the smallest), read per candidate by a
                -- subscript of the subqueries below (evaluated once) - a join of player_pace was planned as a nested
                -- loop over it for every candidate, a jsonb object costs a search per candidate. 0 = no pace (a pace is
                -- never 0): an array with NULLs costs a walk of its null bitmap per subscript, one without is O(1)
                SELECT array_agg(COALESCE(pace.paced, 0) ORDER BY sizes.pieces_count) AS paces, min(sizes.pieces_count) AS first_size
                FROM generate_series((SELECT min(pieces_count) FROM player_pace), (SELECT max(pieces_count) FROM player_pace)) AS sizes (pieces_count)
                LEFT JOIN player_pace pace ON pace.pieces_count = sizes.pieces_count
            ),
        ";

        $notSecret = self::NOT_SECRET;
        $rated = TimePredictionCalculator::RATED_INDICES;
        $shrunk = $rated - 1;
        // The finished prior the daily fit stored per puzzle (difficulty_prior_puzzle.prior_log - the prior chain's
        // value, computed from the same sums the other readers build it from), read from its copy on the difficulty row
        // `pd` already joined: no lookup of its own. Measured 2026-10-19 on "any unsolved + budget": deriving it from the
        // group and the puzzle's share (two lookups per candidate) 225 ms, one lookup of difficulty_prior_puzzle 140 ms,
        // the copy 95 ms (main 56 ms)
        $joins = "
    CROSS JOIN LATERAL (
        SELECT NULLIF(((SELECT paces FROM pace_by_size))[p.pieces_count - (SELECT first_size FROM pace_by_size) + 1], 0) AS paced
    ) ppace
";

        $prior = "CASE WHEN {$notSecret} THEN pd.prior_log END";
        $tau = 'CAST(:centreTau AS double precision)';
        // One arm per difficulty source, so a missing difficulty stays NULL (GREATEST() would turn NULL into 1)
        $centre = "CASE
            WHEN ppace.paced IS NULL THEN NULL
            WHEN pd.sample_size >= {$rated} AND pd.difficulty_score > 0
                THEN GREATEST(round(ppace.paced * pd.difficulty_score)::int, 1)
            WHEN pd.sample_size BETWEEN 1 AND {$shrunk} AND pd.sum_log_indices IS NOT NULL
                THEN GREATEST(round(ppace.paced * exp((pd.sum_log_indices + {$tau} * COALESCE({$prior}, 0)) / (pd.sample_size + {$tau})))::int, 1)
        END";

        return [$cte, $joins, $centre, $params];
    }

    private static function groupCondition(PiecesGroup $group, string $column): string
    {
        return match ($group) {
            PiecesGroup::UpTo300 => "{$column} <= 300",
            PiecesGroup::FiveHundred => "{$column} = 500",
            PiecesGroup::Thousand => "{$column} = 1000",
            PiecesGroup::From1500 => "{$column} >= 1500",
            PiecesGroup::Odd => "({$column} > 300 AND {$column} < 1500 AND {$column} NOT IN (500, 1000))",
        };
    }

    private static function lateralPace(string $alias, string $piecesCount): string
    {
        return "
            LEFT JOIN LATERAL (
                SELECT h.drift, h.spread
                FROM player_pace_history h
                WHERE h.player_id = :playerId AND h.pieces_count = {$piecesCount}
                ORDER BY h.valid_from DESC, h.valid_from_tracked_at DESC, h.qualifying_count DESC
                LIMIT 1
            ) {$alias} ON true
        ";
    }

    private static function int(mixed $value): null|int
    {
        return is_int($value) || is_string($value) && is_numeric($value) ? (int) $value : null;
    }

    private static function float(mixed $value): null|float
    {
        return is_float($value) || is_int($value) || is_string($value) && is_numeric($value) ? (float) $value : null;
    }
}
