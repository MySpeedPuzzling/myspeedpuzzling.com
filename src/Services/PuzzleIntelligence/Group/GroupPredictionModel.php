<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Group;

use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;
use SpeedPuzzling\Web\Value\GroupCoordination;
use SpeedPuzzling\Web\Value\GroupCorrection;
use SpeedPuzzling\Web\Value\GroupCorrectionInputs;
use SpeedPuzzling\Web\Value\GroupModelParameters;

/**
 * The pair/team prediction model (docs/features/puzzle-intelligence/README.md "Pair and team predictions") - never
 * shown, side by side only. Pure: works on a GroupResultSet, no database.
 *
 * ln t̂ = ln c(size, first try / repeat, unknown members) + ln D + ln 1 / R + s + o
 * - R = Σ 1 / (paceᵢ × e^driftᵢ) of the members with a pace before the solve, every unknown member (guest, no pace)
 *   counted with the mean rate of the known ones (R × members ÷ known);
 * - D = the puzzle's shown difficulty as of the solve: the median index from 5 indices on, 1-4 indices shrunk toward the
 *   picture estimate with the shown model's τ, none: the estimate alone, else the average puzzle;
 * - c = the median of t ÷ (D ÷ R) per bucket on the fit window (GroupExpectation's rule with unknown members);
 * - s = the pair/team's synergy as of the result: its earlier residuals, fading with a half-life, shrunk toward its
 *   members' offsets over all their pairs/teams with a pseudo-count κ (one for pairs/teams whose every member is known,
 *   one with unknown members - their unknown pace is part of what s learns), κ by a grid on the fit window's last 91 days;
 * - o = shrunk centre offsets per the pair/team's experience, the difficulty's source and whether it was at an event;
 * - a repeat after the pair/team's own earlier time on the puzzle: that time × a fitted ratio instead.
 * Windows: the residual's scale per factor level (raking), quantiles of the scaled residual per kind - out of the fit
 * window's sequential (as-of) residuals.
 *
 * The reference (`group_baseline`): GroupExpectation's coordination rule alone, as of the solve - every member a
 * registered player with a pace before it, a rated puzzle (5+ indices), c per size × first try / repeat, no drift.
 *
 * Version 2 (docs/features/pair-team-predictions/README.md "Model v2", evaluation.md) - each part switchable
 * (GroupModelParameters::V2_PARTS), version 1 = every one of them off:
 * - H1 `sizes`: c per actual size 2, 3, 4, 5, 6+ (a thin bucket from ln c = a + b ln size of its kind);
 * - H2 `knowers`: c and the window's kind by who of the members had solved the puzzle before (GroupResultSetLoader::
 *   knowers()) - a repeat by none / some / all of them, a first try by nobody / somebody (the README's "replace the
 *   flag" was neutral on first tries and 6-7 % worse on those somebody knew: evaluation.md "H2");
 * - H3 `puzzle`: a per-puzzle "splits well" offset - the puzzle's earlier non-event residuals after the synergy and the
 *   centre offsets, fading with the synergy's half-life, shrunk toward 0 with a κ fitted like the synergy's; only results
 *   strictly before (by the as-of tuple) feed it;
 * - H5 `window_levels`: the window's kind × experience level and size 5+; `calibration`: the window scale's
 *   out-of-period factor per slice level (50 % and 80 % apart) from a fit 91 days before the cut replayed on those 91
 *   days - and the "rough" flag: the prediction's expected error (mean |scaled residual| of its kind × its scale) above
 *   ROUGH_ERROR.
 *
 * Version 3 (docs/features/pair-team-predictions/README.md "Model v3") - never shown, side by side only: v2 (the same
 * base, fitted the same way) × e^(correction), GroupCorrection's explicit terms fitted on v2's sequential residuals
 * (correct(), GroupCorrectionFitter), applied in replay() after predictRow() - predictRow() itself, the forward path and
 * the frozen shown predictions stay v2 (MODEL_VERSION). Each part switchable (GroupModelParameters::V3_PARTS).
 */
final class GroupPredictionModel
{
    public const int MODEL_VERSION = 2;
    /** The versions the daily job fits and writes side by side (v1 until a later step switches) */
    public const array VERSIONS = [1, 2, 3];
    /**
     * The fingerprint's own format, never the model version: both versions share group_prediction_input (one row per
     * time) and v1's stored fingerprints (made with version 1 in the hash) must stay valid - a changed one rewrites the
     * time's rows as reconstructed, live ones included
     */
    public const int FINGERPRINT_FORMAT = 1;
    /** Model v2's parts the evaluation did not keep (docs/features/pair-team-predictions/evaluation.md) - off in the daily v2 fit */
    public const array KILLED_PARTS = [GroupModelParameters::PART_KNOWERS, GroupModelParameters::PART_PUZZLE, GroupModelParameters::PART_CALIBRATION];
    /** Model v3's parts the evaluation did not keep (docs/features/pair-team-predictions/evaluation.md "Model v3") - off in the daily v3 fit */
    public const array V3_KILLED_PARTS = [GroupModelParameters::PART_CORRECTION_VOLUME, GroupModelParameters::PART_CORRECTION_HISTORY, GroupModelParameters::PART_CORRECTION_UNRATED, GroupModelParameters::PART_CORRECTION_WINDOWS];
    /** H1: sizes from this on share a coordination bucket ("6+") */
    public const int LARGEST_SIZE = 6;
    /** H3 */
    public const array PUZZLE_KAPPA_GRID = [0.25, 0.5, 1.0, 2.0, 3.0, 5.0, 10.0, 20.0, 40.0, 80.0, 160.0];
    /** H5: a calibration level needs this many out-of-period residuals; its log factor is shrunk n ÷ (n + CALIBRATION_SHRINK) */
    public const int MINIMUM_CALIBRATION_LEVEL = 100;
    public const float CALIBRATION_SHRINK = 100.0;
    public const int CALIBRATION_ROUNDS = 6;
    private const string FLAG_FIRST_KNOWN = '1k';

    /** The "rough" flag: a prediction whose expected error (mean |ln actual ÷ predicted|) is above this */
    public const float ROUGH_ERROR = 0.15;

    /** Results a coordination bucket needs, else the bucket without unknown members, else the seed */
    public const int MINIMUM_BUCKET = GroupCoordination::MINIMUM_SAMPLES;
    /** Centre offsets: median × n ÷ (n + this) */
    public const float OFFSET_SHRINK = 200.0;
    public const int MINIMUM_SCALE_LEVEL = 100;
    public const int SCALE_ROUNDS = 8;
    /**
     * The window's factors (v1): kind, the difficulty's source, unknown members, experience, size - v2's window levels
     * add kind × experience (scaleLevels()). Not "at an event": its
     * scale (0.94) narrowed windows that are too narrow at events out of period already (80 % hits 76.8 → 74.1 / 78.1 →
     * 75.4 on the two splits) - the event keeps its centre offset only
     */
    public const int SCALE_FACTORS = 5;
    public const int MINIMUM_QUANTILE_ROWS = 30;
    public const float MEMBER_KAPPA = 5.0;
    public const float HALF_LIFE_DAYS = 180.0;
    public const int VALIDATION_DAYS = 91;
    /** @var list<float> */
    public const array KAPPA_KNOWN_GRID = [1.0, 2.0, 3.0, 5.0, 8.0, 12.0, 20.0, 32.0, 50.0];
    /** @var list<float> */
    public const array KAPPA_UNKNOWN_GRID = [0.25, 0.5, 1.0, 2.0, 3.0, 5.0];
    public const float DEFAULT_KAPPA_KNOWN = 3.0;
    public const float DEFAULT_KAPPA_UNKNOWN = 1.0;
    /** @var list<float> the window's quantiles: 80 % low, 50 % low, 50 % high, 80 % high */
    public const array QUANTILES = [0.10, 0.25, 0.75, 0.90];

    private const float DAY = 86400.0;

    /**
     * What a time's group prediction was made for: when it changes (another pair/team, puzzle, day, first-try flag,
     * unboxed, a secret puzzle revealed) the stored rows are made again.
     */
    public static function fingerprint(string $teamId, string $puzzleId, int $pieces, float $solved, bool $first, bool $unboxed, bool $secret): string
    {
        return md5(implode('|', [self::FINGERPRINT_FORMAT, $teamId, $puzzleId, $pieces, sprintf('%.0f', $solved), (int) $first, (int) $unboxed, (int) $secret]));
    }

    /**
     * fingerprint() as an SQL expression over a puzzle_solving_time and a puzzle alias, for a puzzle that is or is not
     * secret - the caller says which, or asks for both. Null for a solo result. SuspicionSqlParityTest keeps the two
     * equal.
     */
    public static function fingerprintSql(string $timeAlias, string $puzzleAlias, bool $secret): string
    {
        return sprintf(
            "md5('%1\$d|' || %2\$s.puzzling_team_id || '|' || %2\$s.puzzle_id || '|' || %3\$s.pieces_count || '|' || ROUND(EXTRACT(EPOCH FROM COALESCE(%2\$s.finished_at, %2\$s.tracked_at))) || '|' || %2\$s.first_attempt::int || '|' || %2\$s.unboxed::int || '|%4\$d')",
            self::FINGERPRINT_FORMAT,
            $timeAlias,
            $puzzleAlias,
            (int) $secret,
        );
    }

    public static function experienceBucket(int $earlier): string
    {
        return match (true) {
            $earlier <= 0 => '0',
            $earlier <= 2 => '1-2',
            $earlier <= 9 => '3-9',
            default => '10+',
        };
    }

    public static function windowBucket(string $kind, int $earlier, int $unknown, string $source, int $size): string
    {
        return sprintf('%s|e%s|u%d|%s|%d', $kind, self::experienceBucket($earlier), min($unknown, 2), $source, $size);
    }

    /**
     * Version 2's bucket: the kind (none / some / all members knew the puzzle, or own), the actual size (6+) and whether
     * the prediction is rough.
     */
    public static function windowBucketV2(string $kind, int $earlier, int $unknown, string $source, int $members, bool $rough): string
    {
        return sprintf('%s|e%s|u%d|%s|%s|%s', $kind, self::experienceBucket($earlier), min($unknown, 2), $source, self::sizeLabel($members), $rough ? 'rough' : 'firm');
    }

    public static function sizeLabel(int $members): string
    {
        return $members >= self::LARGEST_SIZE ? self::LARGEST_SIZE . '+' : (string) $members;
    }

    /**
     * The gate's slices of a stored group row (its window bucket): size, the pair/team's experience, unknown members, and
     * whether a repeat came after the pair/team's own earlier time; version 2 also who knew the puzzle and "rough".
     *
     * @return list<string>
     */
    public static function slicesOfBucket(string $bucket): array
    {
        $parts = explode('|', $bucket);

        if (count($parts) !== 5 && count($parts) !== 6) {
            return [];
        }

        [$kind, $experience, $unknown, , $size] = $parts;
        $slices = ['size ' . $size, 'experience ' . substr($experience, 1), 'unknown members ' . substr($unknown, 1)];

        if ($kind === GroupReplay::KIND_OWN) {
            $slices[] = 'own earlier time';
        }

        if (in_array($kind, [GroupReplay::KIND_NONE, GroupReplay::KIND_SOME, GroupReplay::KIND_ALL], true)) {
            $slices[] = 'knowers ' . $kind;
        }

        if ($kind === GroupReplay::KIND_FIRST_KNOWN) {
            $slices[] = 'first try somebody knew';
        }

        if (($parts[5] ?? null) === 'rough') {
            $slices[] = 'rough';
        }

        return $slices;
    }

    /**
     * H2: who of the members had solved the puzzle before the result - none, some, all (a guest never counts as one).
     */
    public static function knowersKind(GroupResultSet $set, int $i): string
    {
        return self::knowersKindOf($set->knowers[$i], $set->members[$i]);
    }

    private static function knowersKindOf(int $knowers, int $members): string
    {
        return match (true) {
            $knowers <= 0 => GroupReplay::KIND_NONE,
            $knowers >= $members => GroupReplay::KIND_ALL,
            default => GroupReplay::KIND_SOME,
        };
    }

    /**
     * The puzzle's log difficulty as of the result and what it rests on - the shown model's rule
     * (TimePredictionCalculator::logDifficulty()) with the picture estimate as the prior.
     *
     * @return array{0: float, 1: string}
     */
    public static function logDifficulty(GroupResultSet $set, int $i, float $tau): array
    {
        return self::logDifficultyOf($set->k[$i], $set->sumLog[$i], $set->score[$i], $set->imageLog[$i], $tau);
    }

    /**
     * @return array{0: float, 1: string}
     */
    public static function logDifficultyOf(int $k, float $sumLog, null|float $score, null|float $image, float $tau): array
    {
        $shown = TimePredictionCalculator::logDifficulty($k, $sumLog, $score, $image, $tau);

        if ($shown !== null) {
            return [$shown[0], $shown[1]->value];
        }

        return $k >= TimePredictionCalculator::RATED_INDICES || $image === null ? [0.0, 'none'] : [$image, 'image'];
    }

    /**
     * Fits the model on the results solved before $cut (all of them for the daily fit); every result after it is then
     * predicted as of its moment by replay() - nothing of it was seen.
     *
     * @param list<string> $off parts switched off (GroupModelParameters::PARTS)
     * @param int $modelVersion 1 = every v2 part off (GroupModelParameters::isOn())
     */
    public function fit(GroupResultSet $set, float $cut, float $tau, array $off = [], int $modelVersion = self::MODEL_VERSION): GroupModelParameters
    {
        $count = $set->count();
        $parameters = new GroupModelParameters($modelVersion, $tau, $off, [], self::DEFAULT_KAPPA_KNOWN, self::DEFAULT_KAPPA_UNKNOWN, null, self::MEMBER_KAPPA, [], [], [], log(TimePredictionCalculator::DEFAULT_IMPROVEMENT_RATIO), [], [], [], []);
        $inFit = [];

        for ($i = 0; $i < $count; $i++) {
            $inFit[$i] = $set->isPredictable($i) && $set->solved[$i] < $cut;
        }

        // 1. The coordination constants and the reference's
        $coordination = [];
        $sizes = [];
        $baseline = [];

        foreach ($inFit as $i => $fitted) {
            if (!$fitted) {
                continue;
            }

            [$logDifficulty] = self::logDifficulty($set, $i, $tau);
            $y = log($set->seconds[$i]);
            $key = self::coordinationKey(self::sizeOf($set, $i, $parameters), self::flagOf($set, $i, $parameters), $set->unknown[$i]);
            $coordination[$key][] = $y - $logDifficulty - $this->pacePart($set, $i, $parameters);
            $sizes[$key][] = $set->members[$i];

            if (self::hasBaseline($set, $i)) {
                $baseline[GroupCoordination::sizeGroup($set->members[$i]) . '|' . (int) $set->first[$i]][] = $y - log((float) $set->score[$i]) + log($set->rateWithoutDrift[$i]);
            }
        }

        $coordinationMedians = self::medians($coordination, self::MINIMUM_BUCKET);
        $parameters = self::with(
            $parameters,
            coordination: $coordinationMedians,
            baselineCoordination: self::medians($baseline, self::MINIMUM_BUCKET),
            coordinationCurve: $parameters->isOn(GroupModelParameters::PART_SIZES) ? self::coordinationCurve($coordinationMedians, $coordination) : [],
        );
        unset($coordination, $sizes);
        $residuals = self::residualsOf($set, $this->bases($set, $parameters));

        // 2. κ on the fit window's last 91 days (first tries), the synergy with it
        $validation = [];

        foreach ($inFit as $i => $fitted) {
            if ($fitted && $set->first[$i] && $set->solved[$i] >= $cut - self::VALIDATION_DAYS * self::DAY) {
                $validation[] = $i;
            }
        }

        $halfLife = $parameters->isOn(GroupModelParameters::PART_DECAY) ? self::HALF_LIFE_DAYS : null;
        $parameters = self::with($parameters, halfLifeDays: $halfLife);
        $kappa = [self::DEFAULT_KAPPA_KNOWN, self::DEFAULT_KAPPA_UNKNOWN];
        $validationError = null;

        if ($parameters->isOn(GroupModelParameters::PART_SYNERGY) && $validation !== []) {
            // κ known moves only the synergy of pairs/teams without unknown members, κ unknown only the others' (the
            // members' offsets do not depend on either): two one-dimensional grids find the two-dimensional optimum
            $errors = [];

            foreach ([0 => self::KAPPA_KNOWN_GRID, 1 => self::KAPPA_UNKNOWN_GRID] as $which => $grid) {
                $best = null;

                foreach ($grid as $candidate) {
                    $tried = $which === 0 ? [$candidate, $kappa[1]] : [$kappa[0], $candidate];
                    [$synergy] = $this->synergy($set, $residuals, self::with($parameters, kappaKnown: $tried[0], kappaUnknown: $tried[1]));
                    $error = 0.0;

                    foreach ($validation as $i) {
                        if (($set->unknown[$i] === 0) === ($which === 0)) {
                            $error += abs((float) $residuals[$i] - $synergy[$i]);
                        }
                    }

                    if ($best === null || $error < $best - 1e-12) {
                        $best = $error;
                        $kappa = $tried;
                    }
                }

                $errors[] = $best;
            }

            $validationError = array_sum($errors) / count($validation);
        }

        $parameters = self::with($parameters, kappaKnown: $kappa[0], kappaUnknown: $kappa[1]);
        [$synergy, $experience] = $this->synergy($set, $residuals, $parameters);

        // 3. Centre offsets: experience, then the difficulty's source
        $byExperience = [];

        foreach ($inFit as $i => $fitted) {
            if ($fitted) {
                $byExperience[self::experienceBucket($experience[$i])][] = (float) $residuals[$i] - $synergy[$i];
            }
        }

        $experienceOffsets = $parameters->isOn(GroupModelParameters::PART_OFFSETS) ? self::shrunkMedians($byExperience) : [];
        $bySource = [];

        foreach ($inFit as $i => $fitted) {
            if ($fitted) {
                $bySource[self::logDifficulty($set, $i, $tau)[1]][] = (float) $residuals[$i] - $synergy[$i] - ($experienceOffsets[self::experienceBucket($experience[$i])] ?? 0.0);
            }
        }

        $sourceOffsets = $parameters->isOn(GroupModelParameters::PART_OFFSETS) ? self::shrunkMedians($bySource) : [];
        $byEvent = [];

        foreach ($inFit as $i => $fitted) {
            if ($fitted) {
                $byEvent[self::eventKey($set->competition[$i])][] = (float) $residuals[$i] - $synergy[$i]
                    - ($experienceOffsets[self::experienceBucket($experience[$i])] ?? 0.0)
                    - ($sourceOffsets[self::logDifficulty($set, $i, $tau)[1]] ?? 0.0);
            }
        }

        $eventOffsets = $parameters->isOn(GroupModelParameters::PART_EVENT) ? self::shrunkMedians($byEvent) : [];
        $parameters = self::with($parameters, experienceOffsets: $experienceOffsets, sourceOffsets: $sourceOffsets, eventOffsets: $eventOffsets);

        // 3b. H3: the "splits well" puzzle offset's κ on the same validation first tries
        $puzzleKappa = $parameters->puzzleKappa;
        $puzzleValidationError = null;

        if ($parameters->isOn(GroupModelParameters::PART_PUZZLE) && $validation !== []) {
            [$puzzleStates, $netResiduals] = $this->puzzleEvidence($set, $residuals, $synergy, $experience, $parameters);
            $puzzleWeights = [];
            $puzzleSums = [];

            foreach ($puzzleStates as $i => [$weight, $sum, $last]) {
                [$puzzleWeights[$i], $puzzleSums[$i]] = self::fadedPuzzle($weight, $sum, $last, $set->solved[$i], $parameters->halfLifeDays);
            }

            unset($puzzleStates);
            $best = null;

            foreach (self::PUZZLE_KAPPA_GRID as $candidate) {
                $error = 0.0;

                foreach ($validation as $i) {
                    $error += abs((float) $netResiduals[$i] - $puzzleSums[$i] / ($puzzleWeights[$i] + $candidate));
                }

                if ($best === null || $error < $best - 1e-12) {
                    $best = $error;
                    $puzzleKappa = $candidate;
                }
            }

            $puzzleValidationError = (float) $best / count($validation);
            unset($puzzleWeights, $puzzleSums, $netResiduals);
        }

        // 4. A repeat after the pair/team's own time on the puzzle
        $ratios = [];

        foreach ($this->ownEarlier($set, $parameters) as $i => $earlier) {
            if ($earlier !== null && $inFit[$i]) {
                $ratios[] = log($set->seconds[$i]) - $earlier;
            }
        }

        $parameters = self::with(
            $parameters,
            repeatLogRatio: $ratios !== [] ? self::median($ratios) : log(TimePredictionCalculator::DEFAULT_IMPROVEMENT_RATIO),
            puzzleKappa: $puzzleKappa,
        );

        // 5. The windows on the fit window's residuals (the centre without a window first)
        $replay = $this->replay($set, $parameters, withWindows: false);
        $parameters = $this->fitWindows($set, $replay, $inFit, $parameters);
        unset($replay);

        // 6. H5: the window's out-of-period calibration - the same model fitted 91 days earlier, replayed on those days
        $calibrationRows = 0;

        if ($parameters->isOn(GroupModelParameters::PART_CALIBRATION)) {
            [$calibration, $calibrationRows] = $this->calibrate($set, $cut, $tau, $off, $modelVersion, $parameters);
            $parameters = self::with($parameters, calibration: $calibration);
        }

        $fitRows = count(array_filter($inFit));

        $parameters = self::with($parameters, summary: [
            'fit_rows' => $fitRows,
            'fit_first_tries' => count(array_filter($inFit, static fn (bool $fitted, int $i): bool => $fitted && $set->first[$i], ARRAY_FILTER_USE_BOTH)),
            'validation_rows' => count($validation),
            'validation_error' => $validationError !== null ? round($validationError, 5) : '-',
            'kappa_known' => $kappa[0],
            'kappa_unknown' => $kappa[1],
            'repeat_ratio' => round(exp($parameters->repeatLogRatio), 4),
            'repeat_ratio_samples' => count($ratios),
            'coordination_buckets' => count($parameters->coordination),
        ] + ($modelVersion >= 2 ? [
            'puzzle_kappa' => $parameters->isOn(GroupModelParameters::PART_PUZZLE) ? $puzzleKappa : '-',
            'puzzle_validation_error' => $puzzleValidationError !== null ? round($puzzleValidationError, 5) : '-',
            'calibration_rows' => $calibrationRows,
            'calibration_levels' => count($parameters->calibration),
        ] : []));

        return $modelVersion >= 3 ? $this->correct($set, $cut, $parameters) : $parameters;
    }

    /**
     * Model v3 on top of a v2 fit already made with the same cut (the daily job's - the base is the same either way):
     * relabelled version 3 with v3's parts switched by $off, then corrected.
     *
     * @param list<string> $off
     */
    public function correctFrom(GroupResultSet $set, float $cut, GroupModelParameters $v2, array $off): GroupModelParameters
    {
        return $this->correct($set, $cut, self::relabel($v2, 3, $off, null));
    }

    /**
     * v3's correction (GroupCorrection) fitted on the replay of the parameters without one (v2's centres as of each
     * result, nothing of the result itself) over the results solved before the cut; with corr_windows the windows
     * re-fitted around the corrected centre (else v2's scale and quantiles stay).
     */
    private function correct(GroupResultSet $set, float $cut, GroupModelParameters $parameters): GroupModelParameters
    {
        $parameters = self::relabel($parameters, $parameters->modelVersion, $parameters->off, null);
        $terms = array_keys(array_filter(GroupCorrection::TERMS, static fn (string $part): bool => $parameters->isOn($part)));
        $withOffsets = $parameters->isOn(GroupModelParameters::PART_CORRECTION_BRAND);

        if ($terms === [] && !$withOffsets) {
            return $parameters;
        }

        $replay = $this->replay($set, $parameters, withWindows: false);
        $design = [];
        $residuals = [];
        $groups = [];
        $solved = [];

        foreach ($this->correctionInputs($set, $replay) as $i => $inputs) {
            if ($set->solved[$i] >= $cut || !self::corrects($replay->kind[$i])) {
                continue;
            }

            $values = GroupCorrection::terms($inputs);
            $row = [1.0];

            foreach ($terms as $term) {
                $row[] = $values[$term];
            }

            $design[] = $row;
            $residuals[] = log($set->seconds[$i]) - (float) $replay->centre[$i];
            $groups[] = $withOffsets ? GroupCorrection::offsetKey($inputs) : null;
            $solved[] = $set->solved[$i];
        }

        unset($replay);
        $correction = (new GroupCorrectionFitter())->fit($terms, $design, $residuals, $groups, $solved, $withOffsets);
        unset($design, $residuals, $groups, $solved);

        if ($correction === null) {
            return $parameters;
        }

        $parameters = self::relabel($parameters, $parameters->modelVersion, $parameters->off, $correction);

        if ($parameters->isOn(GroupModelParameters::PART_CORRECTION_WINDOWS)) {
            $inFit = [];

            for ($i = 0, $count = $set->count(); $i < $count; $i++) {
                $inFit[$i] = $set->isPredictable($i) && $set->solved[$i] < $cut;
            }

            $parameters = $this->fitWindows($set, $this->replay($set, $parameters, withWindows: false), $inFit, $parameters);
        }

        return self::with($parameters, summary: [...$parameters->summary, ...$correction->summary, 'correction' => implode(' ', array_map(
            static fn (string $term, float $value): string => sprintf('%s=%.4f', $term, $value),
            array_keys($correction->coefficients),
            $correction->coefficients,
        ))]);
    }

    /**
     * Whether v3 corrects a prediction of this kind: not a repeat after the pair's/team's own earlier time - that one
     * starts from the time itself, and the terms fitted on the others made it 2 % worse on both cuts (evaluation.md
     * "Model v3"); it stays v2's.
     */
    public static function corrects(null|string $kind): bool
    {
        return $kind !== null && $kind !== GroupReplay::KIND_OWN;
    }

    /**
     * Model v3's inputs of every predicted result of a replay (GroupCorrectionInputs), in the order of the solves - each
     * as of its result: the set's own as-of columns and the pair's/team's earlier residuals against the replay's
     * centres (v2's - read before any correction moves them), faded and shrunk. Rows without a centre are skipped.
     *
     * @return \Generator<int, GroupCorrectionInputs>
     */
    public function correctionInputs(GroupResultSet $set, GroupReplay $replay): \Generator
    {
        $centres = $replay->centre;
        $halfLife = GroupCorrection::TEAM_HALF_LIFE_DAYS * self::DAY;
        /** @var array<int, array{0: float, 1: float, 2: float}> $teams faded weight, faded residual sum, last solve */
        $teams = [];

        for ($i = 0, $count = $set->count(); $i < $count; $i++) {
            $centre = $centres[$i];

            if ($centre === null) {
                continue;
            }

            $team = $set->team[$i];
            [$weights, $sum, $last] = $teams[$team] ?? [0.0, 0.0, null];
            $fade = $last !== null ? 2.0 ** (-max(0.0, $set->solved[$i] - $last) / $halfLife) : 1.0;
            $weights *= $fade;
            $sum *= $fade;

            yield $i => new GroupCorrectionInputs(
                members: $set->members[$i],
                guests: $set->guests($i),
                first: $set->first[$i],
                competition: $set->competition[$i],
                k: $set->k[$i],
                imageLog: $set->imageLog[$i],
                logDifficulty: (float) $replay->logDifficulty[$i],
                pieces: $set->pieces[$i],
                soloMin: $set->soloMin[$i] ?? 0,
                soloMax: $set->soloMax[$i] ?? 0,
                soloNone: $set->soloNone[$i] ?? 0,
                teamResidual: $sum / ($weights + GroupCorrection::TEAM_PSEUDO_WEIGHT),
                experience: $replay->experience[$i],
                daysSinceTeam: $last !== null ? max(0.0, $set->solved[$i] - $last) / self::DAY : null,
                brandId: $set->brandIdOf($i),
            );

            $teams[$team] = [$weights + 1.0, $sum + log($set->seconds[$i]) - $centre, $set->solved[$i]];
        }
    }

    /**
     * Every result predicted as of its moment with the given fit - each by predictRow() (the forward path's calculator
     * too), fed with the running state of the results before it.
     */
    public function replay(GroupResultSet $set, GroupModelParameters $parameters, bool $withWindows = true): GroupReplay
    {
        $replay = new GroupReplay();
        $ownEarlier = $this->ownEarlier($set, $parameters);
        $count = $set->count();
        // H3: the puzzles' "splits well" sums before each result (they need every earlier result's synergy first)
        $puzzleStates = null;

        if ($parameters->isOn(GroupModelParameters::PART_PUZZLE)) {
            $residuals = self::residualsOf($set, $this->bases($set, $parameters));
            [$synergy, $experience] = $this->synergy($set, $residuals, $parameters);
            [$puzzleStates] = $this->puzzleEvidence($set, $residuals, $synergy, $experience, $parameters);
            unset($residuals, $synergy, $experience);
        }

        /** @var array<int, array{0: float, 1: float, 2: float, 3: int}> $teams weight sum, weighted residual sum, last solve, results */
        $teams = [];
        /** @var array<int, array{0: int, 1: float, 2: int, 3: float}> $members */
        $members = [];

        for ($i = 0; $i < $count; $i++) {
            $team = $set->team[$i];
            $replay->baselineCentre[$i] = null;
            $replay->baselineWindow[$i] = null;
            $replay->puzzleOffset[$i] = null;
            $replay->expectedError[$i] = null;
            $replay->rough[$i] = null;

            if (!$set->isPredictable($i)) {
                $replay->experience[$i] = $teams[$team][3] ?? 0;
                $replay->centre[$i] = null;
                $replay->window[$i] = null;
                $replay->kind[$i] = null;
                $replay->logDifficulty[$i] = null;
                $replay->source[$i] = null;
                $replay->base[$i] = null;
                $replay->synergy[$i] = null;
                $replay->bucket[$i] = null;

                continue;
            }

            $players = $set->registeredMembers($i);
            $memberStates = [];

            foreach ($players as $player) {
                $memberStates[] = $members[$player] ?? [0, 0.0, 0, 0.0];
            }

            [$weights, $sum, $last, $results] = $teams[$team] ?? [0.0, 0.0, $set->solved[$i], 0];
            [$puzzleWeight, $puzzleSum, $puzzleLast] = $puzzleStates[$i] ?? [0.0, 0.0, $set->solved[$i]];
            $prediction = self::predictRow($parameters, new GroupRowInputs(
                at: $set->solved[$i],
                members: $set->members[$i],
                unknown: $set->unknown[$i],
                rate: $set->rate[$i],
                rateWithoutDrift: $set->rateWithoutDrift[$i],
                first: $set->first[$i],
                knowers: $set->knowers[$i],
                competition: $set->competition[$i],
                k: $set->k[$i],
                sumLog: $set->sumLog[$i],
                score: $set->score[$i],
                imageLog: $set->imageLog[$i],
                experience: $results,
                teamWeights: $weights,
                teamSum: $sum,
                teamLast: $last,
                memberStates: $memberStates,
                ownEarlier: $ownEarlier[$i],
                puzzleWeight: $puzzleWeight,
                puzzleSum: $puzzleSum,
                puzzleLast: $puzzleLast,
            ), $withWindows);

            $replay->experience[$i] = $results;
            $replay->centre[$i] = $prediction->centre;
            $replay->window[$i] = $prediction->window;
            $replay->kind[$i] = $prediction->kind;
            $replay->logDifficulty[$i] = $prediction->logDifficulty;
            $replay->source[$i] = $prediction->source;
            $replay->base[$i] = $prediction->base;
            $replay->synergy[$i] = $prediction->synergy;
            $replay->bucket[$i] = $prediction->bucket;
            $replay->puzzleOffset[$i] = $prediction->puzzleOffset;
            $replay->expectedError[$i] = $prediction->expectedError;
            $replay->rough[$i] = $prediction->rough;
            $replay->baselineCentre[$i] = $prediction->baselineCentre;
            $replay->baselineWindow[$i] = $prediction->baselineWindow;

            // The state after it: synergy()'s update, with the result's own residual
            self::addResult($teams, $members, $team, $players, $set->unknown[$i] === 0, log($set->seconds[$i]) - $prediction->base, $set->solved[$i], $parameters);
        }

        // Model v3: v2's centre (and its window) moved by the correction - as of each result, on v2's own residuals
        $correction = $parameters->correction;

        if ($correction !== null) {
            foreach ($this->correctionInputs($set, $replay) as $i => $inputs) {
                if (!self::corrects($replay->kind[$i])) {
                    continue;
                }

                $shift = $correction->shift($inputs);
                $replay->centre[$i] = (float) $replay->centre[$i] + $shift;
                $window = $replay->window[$i];

                if ($window !== null) {
                    $replay->window[$i] = [$window[0] + $shift, $window[1] + $shift, $window[2] + $shift, $window[3] + $shift];
                }
            }
        }

        return $replay;
    }

    /**
     * One pair/team prediction from its inputs as of its moment - THE calculator: the replay of every stored result and
     * the forward path ("this line-up, this puzzle, now" - GroupForwardState, GetLineUpEstimateInputs) both call it, so a
     * shown estimate is computed by the same code the evaluation measured. Pure.
     */
    public static function predictRow(GroupModelParameters $parameters, GroupRowInputs $in, bool $withWindows = true): GroupRowPrediction
    {
        [$logDifficulty, $source] = self::logDifficultyOf($in->k, $in->sumLog, $in->score, $in->imageLog, $parameters->tau);
        $base = self::coordinationFor($in->members, $in->unknown, $in->first, $in->knowers, $parameters) + $logDifficulty
            + self::pacePartOf($in->rate, $in->rateWithoutDrift, $in->members, $in->unknown, $parameters);
        $known = $in->unknown === 0;
        [$weights, $sum] = self::fadedTeam($in->teamWeights, $in->teamSum, $in->teamLast, $in->experience, $in->at, $parameters);
        $synergy = self::synergyFrom($weights, $sum, self::memberPrior($in->memberStates, $known, $parameters), $known, $parameters);
        $puzzleOffset = null;

        if ($in->ownEarlier !== null) {
            $kind = GroupReplay::KIND_OWN;
            $centre = $in->ownEarlier + $parameters->repeatLogRatio;
        } else {
            $kind = self::kindFor($in->first, $in->knowers, $in->members, $parameters);
            // The order of v1's additions (its replay stays bit for bit the same)
            $centre = $base + $synergy
                + ($parameters->experienceOffsets[self::experienceBucket($in->experience)] ?? 0.0)
                + ($parameters->sourceOffsets[$source] ?? 0.0)
                + ($parameters->eventOffsets[self::eventKey($in->competition)] ?? 0.0);
            $puzzleOffset = 0.0;

            if ($parameters->isOn(GroupModelParameters::PART_PUZZLE)) {
                $puzzleOffset = self::puzzleOffsetOf($in->puzzleWeight, $in->puzzleSum, $in->puzzleLast, $in->at, $parameters);
                $centre += $puzzleOffset;
            }
        }

        $window = null;
        $expectedError = null;
        $rough = null;

        if ($withWindows) {
            $scale = self::scaleOf($parameters->scaleFactors, self::scaleLevelsOf($in->unknown, $in->members, $kind, $source, $in->experience, $parameters));
            $levels = self::calibrationLevelsOf($in->unknown, $in->members, $in->competition, $kind, $source, $in->experience);
            $calibration50 = self::scaleOf($parameters->calibration, self::prefixed('50|', $levels));
            $calibration80 = self::scaleOf($parameters->calibration, self::prefixed('80|', $levels));
            $banded = $parameters->scaleBands !== [] ? $kind . '|' . self::band($scale, $parameters->scaleBands) : null;
            $window = self::window($centre, ($banded !== null ? $parameters->quantiles[$banded] ?? null : null) ?? $parameters->quantiles[$kind] ?? $parameters->quantiles['all'] ?? null, $scale, $calibration50, $calibration80);
            $meanAbsoluteZ = ($banded !== null ? $parameters->meanAbsoluteZ[$banded] ?? null : null) ?? $parameters->meanAbsoluteZ[$kind] ?? $parameters->meanAbsoluteZ['all'] ?? null;

            if ($meanAbsoluteZ !== null) {
                $expectedError = $meanAbsoluteZ * $scale * sqrt($calibration50 * $calibration80);
                $rough = $expectedError > self::ROUGH_ERROR;
            }
        }

        $bucket = $parameters->modelVersion >= 2
            ? self::windowBucketV2($kind, $in->experience, $in->unknown, $source, $in->members, $rough === true)
            : self::windowBucket($kind, $in->experience, $in->unknown, $source, GroupCoordination::sizeGroup($in->members));
        $baselineCentre = null;
        $baselineWindow = null;

        if ($in->unknown === 0 && $in->score !== null && $in->score > 0 && $in->rateWithoutDrift > 0) {
            $size = GroupCoordination::sizeGroup($in->members);
            $baselineCentre = ($parameters->baselineCoordination[$size . '|' . (int) $in->first] ?? log(GroupCoordination::seed($in->members, $in->first)))
                + log($in->score) - log($in->rateWithoutDrift);
            $baselineWindow = $withWindows ? self::window($baselineCentre, $parameters->baselineQuantiles[$size] ?? $parameters->baselineQuantiles['all'] ?? null, 1.0) : null;
        }

        return new GroupRowPrediction($centre, $window, $kind, $logDifficulty, $source, $base, $synergy, $puzzleOffset, $expectedError, $rough, $bucket, $baselineCentre, $baselineWindow);
    }

    /**
     * What the forward path needs of the results so far with this fit (the daily job stores it - GroupForwardStateWriter):
     * every pair's/team's synergy sums, every member's offset sums and - with H3 on - every puzzle's "splits well" sums,
     * as they stand after the last result. Sums, not effects: the reader fades and shrinks them with the fit.
     */
    public function forwardState(GroupResultSet $set, GroupModelParameters $parameters): GroupForwardState
    {
        $residuals = self::residualsOf($set, $this->bases($set, $parameters));
        [$synergy, $experience, $teams, $members] = $this->synergy($set, $residuals, $parameters);
        $puzzles = [];

        if ($parameters->isOn(GroupModelParameters::PART_PUZZLE)) {
            [, , $puzzles] = $this->puzzleEvidence($set, $residuals, $synergy, $experience, $parameters);
        }

        return new GroupForwardState($teams, $members, $puzzles);
    }

    /**
     * The reference predicts only what GroupExpectation's rule can: every member known, a rated puzzle.
     */
    public static function hasBaseline(GroupResultSet $set, int $i): bool
    {
        return $set->isPredictable($i) && $set->unknown[$i] === 0 && $set->score[$i] !== null && $set->score[$i] > 0 && $set->rateWithoutDrift[$i] > 0;
    }

    /**
     * The result's kind for the window (and the gate): own earlier time aside, first try / repeat - with H2 a first try
     * that nobody / somebody of the members had solved before, a repeat by who of them knew the puzzle (none / some / all).
     */
    public static function kindOf(GroupResultSet $set, int $i, GroupModelParameters $parameters): string
    {
        return self::kindFor($set->first[$i], $set->knowers[$i], $set->members[$i], $parameters);
    }

    private static function kindFor(bool $first, int $knowers, int $members, GroupModelParameters $parameters): string
    {
        if ($parameters->isOn(GroupModelParameters::PART_KNOWERS)) {
            if ($first) {
                return $knowers > 0 ? GroupReplay::KIND_FIRST_KNOWN : GroupReplay::KIND_FIRST;
            }

            return self::knowersKindOf($knowers, $members);
        }

        return $first ? GroupReplay::KIND_FIRST : GroupReplay::KIND_REPEAT;
    }

    /**
     * The coordination rule with the model's buckets, c + ln D + ln 1/R, of the predictable results (null for the
     * others) - nothing of the result's own time.
     *
     * @return list<null|float>
     */
    private function bases(GroupResultSet $set, GroupModelParameters $parameters): array
    {
        $bases = [];
        $count = $set->count();

        for ($i = 0; $i < $count; $i++) {
            if (!$set->isPredictable($i)) {
                $bases[] = null;

                continue;
            }

            [$logDifficulty] = self::logDifficulty($set, $i, $parameters->tau);
            $bases[] = self::coordinationFor($set->members[$i], $set->unknown[$i], $set->first[$i], $set->knowers[$i], $parameters) + $logDifficulty
                + self::pacePartOf($set->rate[$i], $set->rateWithoutDrift[$i], $set->members[$i], $set->unknown[$i], $parameters);
        }

        return $bases;
    }

    /**
     * ln c of a first try of $members people, every one with a pace - the coordination factor Insights' "How you do
     * together" names per size (coordinationFor(), the calculator's own buckets).
     */
    public static function firstTryCoordination(GroupModelParameters $parameters, int $members): float
    {
        return self::coordination($parameters, $members, true);
    }

    /**
     * ln c of $members people who all have a pace: a first try (nobody knew the puzzle), or a repeat (every member has
     * seen it) - what Insights' best results together measure against, so they and "How you do together" share one c.
     */
    public static function coordination(GroupModelParameters $parameters, int $members, bool $firstTry): float
    {
        return self::coordinationFor($members, 0, $firstTry, $firstTry ? 0 : $members, $parameters);
    }

    /**
     * ln c of the result: its bucket, else the bucket without unknown members, else (H1) the size curve of its kind with
     * and without unknown members, else the seed.
     */
    private static function coordinationFor(int $members, int $unknownMembers, bool $first, int $knowers, GroupModelParameters $parameters): float
    {
        $size = self::sizeFor($members, $parameters);
        $flag = self::flagFor($first, $knowers, $members, $parameters);
        $unknown = min($unknownMembers, 2);
        // A first try somebody knew (H2, rare) falls back to the first tries' buckets
        $flags = $flag === self::FLAG_FIRST_KNOWN ? [$flag, '1'] : [$flag];

        foreach ($flags as $tried) {
            $coordination = $parameters->coordination[self::coordinationKey($size, $tried, $unknown)]
                ?? $parameters->coordination[self::coordinationKey($size, $tried, 0)]
                ?? null;

            if ($coordination !== null) {
                return $coordination;
            }
        }

        foreach ($flags as $tried) {
            foreach ([$tried . '|' . $unknown, $tried . '|0'] as $curveKey) {
                $curve = $parameters->coordinationCurve[$curveKey] ?? null;

                if ($curve !== null) {
                    return $curve[0] + $curve[1] * log($size);
                }
            }
        }

        return log(GroupCoordination::seed($members, $first));
    }

    /**
     * H1: the coordination bucket's size - actual 2 … 6+ (else GroupExpectation's 2 / 3 / 4+)
     */
    private static function sizeOf(GroupResultSet $set, int $i, GroupModelParameters $parameters): int
    {
        return self::sizeFor($set->members[$i], $parameters);
    }

    private static function sizeFor(int $members, GroupModelParameters $parameters): int
    {
        return $parameters->isOn(GroupModelParameters::PART_SIZES) ? min($members, self::LARGEST_SIZE) : GroupCoordination::sizeGroup($members);
    }

    /**
     * The coordination bucket's kind: 1 / 0 (first try / repeat); with H2 a first try 1 / 1k (nobody / somebody of the
     * members had solved the puzzle before) and a repeat n / s / a (none / some / all of them had)
     */
    private static function flagOf(GroupResultSet $set, int $i, GroupModelParameters $parameters): string
    {
        return self::flagFor($set->first[$i], $set->knowers[$i], $set->members[$i], $parameters);
    }

    private static function flagFor(bool $first, int $knowers, int $members, GroupModelParameters $parameters): string
    {
        if (!$parameters->isOn(GroupModelParameters::PART_KNOWERS)) {
            return (string) (int) $first;
        }

        if ($first) {
            return $knowers > 0 ? self::FLAG_FIRST_KNOWN : '1';
        }

        return substr(self::knowersKindOf($knowers, $members), 0, 1);
    }

    /**
     * H1: per "kind|unknown", ln c = a + b ln size - weighted least squares over the sizes whose bucket has enough results
     * (weights = their results), for the buckets that have too few. Two sizes at least.
     *
     * @param array<int|string, float> $medians
     * @param array<int|string, list<float>> $values
     * @return array<string, list<float>>
     */
    private static function coordinationCurve(array $medians, array $values): array
    {
        $points = [];

        foreach ($medians as $key => $median) {
            [$size, $flag, $unknown] = explode('|', (string) $key);
            $points[$flag . '|' . $unknown][] = [log((float) $size), $median, (float) count($values[$key] ?? [])];
        }

        $curves = [];

        foreach ($points as $curveKey => $list) {
            if (count($list) < 2) {
                continue;
            }

            $weights = array_sum(array_column($list, 2));
            $meanX = array_sum(array_map(static fn (array $point): float => $point[0] * $point[2], $list)) / $weights;
            $meanY = array_sum(array_map(static fn (array $point): float => $point[1] * $point[2], $list)) / $weights;
            $sxx = 0.0;
            $sxy = 0.0;

            foreach ($list as [$x, $y, $w]) {
                $sxx += $w * ($x - $meanX) ** 2;
                $sxy += $w * ($x - $meanX) * ($y - $meanY);
            }

            if ($sxx <= 0.0) {
                continue;
            }

            $slope = $sxy / $sxx;
            $curves[(string) $curveKey] = [round($meanY - $slope * $meanX, 6), round($slope, 6)];
        }

        ksort($curves);

        return $curves;
    }

    private static function centreOffset(GroupModelParameters $parameters, int $experience, string $source, bool $competition): float
    {
        return ($parameters->experienceOffsets[self::experienceBucket($experience)] ?? 0.0)
            + ($parameters->sourceOffsets[$source] ?? 0.0)
            + ($parameters->eventOffsets[self::eventKey($competition)] ?? 0.0);
    }

    /**
     * ln t - the rule's centre
     *
     * @param list<null|float> $bases
     * @return list<null|float>
     */
    private static function residualsOf(GroupResultSet $set, array $bases): array
    {
        $residuals = [];

        foreach ($bases as $i => $base) {
            $residuals[] = $base !== null ? log($set->seconds[$i]) - $base : null;
        }

        return $residuals;
    }

    /**
     * ln 1 / R, the unknown members counted with the known ones' mean rate.
     */
    private function pacePart(GroupResultSet $set, int $i, GroupModelParameters $parameters): float
    {
        return self::pacePartOf($set->rate[$i], $set->rateWithoutDrift[$i], $set->members[$i], $set->unknown[$i], $parameters);
    }

    private static function pacePartOf(float $rate, float $rateWithoutDrift, int $members, int $unknown, GroupModelParameters $parameters): float
    {
        $rate = $parameters->isOn(GroupModelParameters::PART_DRIFT) ? $rate : $rateWithoutDrift;
        $known = $members - $unknown;

        return -log($rate * $members / $known);
    }

    /**
     * Every predictable result's synergy as of it (its pair/team's earlier residuals, fading, shrunk toward the members'
     * offsets) and how many results of the pair/team came before it. In the order of the set (= of the solves). And the
     * state after the last result (forwardState()).
     *
     * @param list<null|float> $residuals
     * @return array{0: list<float>, 1: list<int>, 2: array<int, array{0: float, 1: float, 2: float, 3: int}>, 3: array<int, array{0: int, 1: float, 2: int, 3: float}>}
     */
    private function synergy(GroupResultSet $set, array $residuals, GroupModelParameters $parameters): array
    {
        /** @var array<int, array{0: float, 1: float, 2: float, 3: int}> $teams weight sum, weighted residual sum, last solve, results */
        $teams = [];
        /** @var array<int, array{0: int, 1: float, 2: int, 3: float}> $members results and residual sum - of all, of those with every member known */
        $members = [];
        $synergy = [];
        $experience = [];
        $count = $set->count();

        for ($i = 0; $i < $count; $i++) {
            $residual = $residuals[$i];
            $team = $set->team[$i];

            if ($residual === null) {
                $synergy[] = 0.0;
                $experience[] = $teams[$team][3] ?? 0;

                continue;
            }

            $players = $set->registeredMembers($i);
            $known = $set->unknown[$i] === 0;
            $memberStates = [];

            foreach ($players as $player) {
                $memberStates[] = $members[$player] ?? [0, 0.0, 0, 0.0];
            }

            [$weights, $sum, $last, $results] = $teams[$team] ?? [0.0, 0.0, $set->solved[$i], 0];
            [$weights, $sum] = self::fadedTeam($weights, $sum, $last, $results, $set->solved[$i], $parameters);
            $synergy[] = self::synergyFrom($weights, $sum, self::memberPrior($memberStates, $known, $parameters), $known, $parameters);
            $experience[] = $results;
            self::addResult($teams, $members, $team, $players, $known, $residual, $set->solved[$i], $parameters);
        }

        return [$synergy, $experience, $teams, $members];
    }

    /**
     * The members' offset the synergy shrinks toward - like with like: a pair/team whose every member is known starts
     * from its members' offsets in other such pairs/teams; one with an unknown member from their offsets in all of theirs
     * (the unknown people they bring, often the same family, are part of those).
     *
     * @param list<array{0: int, 1: float, 2: int, 3: float}> $memberStates
     */
    public static function memberPrior(array $memberStates, bool $known, GroupModelParameters $parameters): float
    {
        if (!$parameters->isOn(GroupModelParameters::PART_MEMBER) || $memberStates === []) {
            return 0.0;
        }

        $prior = 0.0;

        foreach ($memberStates as $state) {
            $prior += $known ? $state[3] / ($state[2] + $parameters->memberKappa) : $state[1] / ($state[0] + $parameters->memberKappa);
        }

        return $prior / count($memberStates);
    }

    /**
     * A pair's/team's weight and residual sum faded from its last result to $at
     *
     * @return array{0: float, 1: float}
     */
    public static function fadedTeam(float $weights, float $sum, float $last, int $results, float $at, GroupModelParameters $parameters): array
    {
        if ($parameters->halfLifeDays !== null && $results > 0) {
            $fade = 0.5 ** (($at - $last) / self::DAY / $parameters->halfLifeDays);
            $weights *= $fade;
            $sum *= $fade;
        }

        return [$weights, $sum];
    }

    /**
     * (Σ fade·r + κ·m) ÷ (Σ fade + κ)
     */
    private static function synergyFrom(float $fadedWeights, float $fadedSum, float $prior, bool $known, GroupModelParameters $parameters): float
    {
        $kappa = $known ? $parameters->kappaKnown : $parameters->kappaUnknown;

        return $parameters->isOn(GroupModelParameters::PART_SYNERGY) ? ($fadedSum + $kappa * $prior) / ($fadedWeights + $kappa) : 0.0;
    }

    /**
     * A predictable result's residual into its pair's/team's and its members' sums.
     *
     * @param array<int, array{0: float, 1: float, 2: float, 3: int}> $teams
     * @param array<int, array{0: int, 1: float, 2: int, 3: float}> $members
     * @param list<int> $players
     */
    private static function addResult(array &$teams, array &$members, int $team, array $players, bool $known, float $residual, float $solved, GroupModelParameters $parameters): void
    {
        [$weights, $sum, $last, $results] = $teams[$team] ?? [0.0, 0.0, $solved, 0];
        [$weights, $sum] = self::fadedTeam($weights, $sum, $last, $results, $solved, $parameters);
        $teams[$team] = [$weights + 1.0, $sum + $residual, $solved, $results + 1];

        foreach ($players as $player) {
            $state = $members[$player] ?? [0, 0.0, 0, 0.0];
            $members[$player] = [$state[0] + 1, $state[1] + $residual, $state[2] + ($known ? 1 : 0), $state[3] + ($known ? $residual : 0.0)];
        }
    }

    /**
     * Per result: the log seconds of the same pair/team's latest earlier predictable result on the puzzle when the
     * result is a repeat (null otherwise, or with the part off).
     *
     * @return list<null|float>
     */
    private function ownEarlier(GroupResultSet $set, GroupModelParameters $parameters): array
    {
        $count = $set->count();

        if (!$parameters->isOn(GroupModelParameters::PART_OWN_REPEAT)) {
            return array_fill(0, $count, null);
        }

        $earlier = [];
        $last = [];

        for ($i = 0; $i < $count; $i++) {
            $key = $set->team[$i] . '|' . $set->puzzle[$i];
            $earlier[] = $set->first[$i] === false && isset($last[$key]) ? $last[$key] : null;

            if ($set->isPredictable($i)) {
                $last[$key] = log($set->seconds[$i]);
            }
        }

        return $earlier;
    }

    /**
     * @param array<int, bool> $inFit
     */
    private function fitWindows(GroupResultSet $set, GroupReplay $replay, array $inFit, GroupModelParameters $parameters): GroupModelParameters
    {
        $rows = [];

        foreach ($inFit as $i => $fitted) {
            $centre = $replay->centre[$i];
            $kind = $replay->kind[$i];
            $source = $replay->source[$i];

            if ($fitted && $centre !== null && $kind !== null && $source !== null) {
                $rows[] = [
                    'error' => log($set->seconds[$i]) - $centre,
                    'levels' => self::scaleLevels($set, $i, $kind, $source, $replay->experience[$i], $parameters),
                    'kind' => $kind,
                ];
            }
        }

        // Raking: each factor's level scale = median |error| ÷ the rest of the scale (the kind's absolute, the others
        // relative to the overall median), a few rounds
        $factors = [];
        $levelCount = $rows !== [] ? count($rows[0]['levels']) : 0;

        for ($round = 0; $round < self::SCALE_ROUNDS; $round++) {
            for ($factor = 0; $factor < $levelCount; $factor++) {
                $byLevel = [];
                $all = [];

                foreach ($rows as $row) {
                    $level = $row['levels'][$factor];
                    $scaled = abs($row['error']) / self::scaleOf($factors, $row['levels']);
                    $byLevel[$level][] = $scaled;
                    $all[] = $scaled;
                }

                $overall = $factor === 0 ? 1.0 : self::median($all);

                foreach ($byLevel as $level => $values) {
                    if (count($values) >= self::MINIMUM_SCALE_LEVEL && $overall > 0) {
                        $factors[$level] = ($factors[$level] ?? 1.0) * self::median($values) / $overall;
                    }
                }
            }
        }

        // H5: the tails by how uncertain the prediction is - quantiles per kind and tercile of the scale
        $bands = [];

        if ($parameters->isOn(GroupModelParameters::PART_WINDOW_LEVELS) && count($rows) >= 3 * self::MINIMUM_QUANTILE_ROWS) {
            $scales = array_map(static fn (array $row): float => self::scaleOf($factors, $row['levels']), $rows);
            $bands = [round(self::percentile($scales, 1 / 3), 6), round(self::percentile($scales, 2 / 3), 6)];
        }

        $byKind = [];

        foreach ($rows as $row) {
            $scale = self::scaleOf($factors, $row['levels']);
            $scaled = $row['error'] / $scale;
            $byKind[$row['kind']][] = $scaled;
            $byKind['all'][] = $scaled;

            if ($bands !== []) {
                $byKind[$row['kind'] . '|' . self::band($scale, $bands)][] = $scaled;
            }
        }

        $quantiles = [];
        $meanAbsoluteZ = [];

        foreach ($byKind as $kind => $values) {
            // A kind's band needs as many as a scale level
            if (count($values) >= (str_contains((string) $kind, '|') ? self::MINIMUM_SCALE_LEVEL : self::MINIMUM_QUANTILE_ROWS)) {
                $quantiles[$kind] = self::quantiles($values);
                $meanAbsoluteZ[$kind] = round(array_sum(array_map(abs(...), $values)) / count($values), 6);
            }
        }

        // The reference's window: quantiles of its residual per size
        $bySize = [];

        foreach ($inFit as $i => $fitted) {
            $baselineCentre = $replay->baselineCentre[$i];

            if ($fitted && $baselineCentre !== null) {
                $error = log($set->seconds[$i]) - $baselineCentre;
                $bySize[GroupCoordination::sizeGroup($set->members[$i])][] = $error;
                $bySize['all'][] = $error;
            }
        }

        $baselineQuantiles = [];

        foreach ($bySize as $size => $values) {
            if (count($values) >= self::MINIMUM_QUANTILE_ROWS) {
                $baselineQuantiles[$size] = self::quantiles($values);
            }
        }

        return self::with(
            $parameters,
            scaleFactors: array_map(static fn (float $factor): float => round($factor, 6), $factors),
            quantiles: $quantiles,
            baselineQuantiles: $baselineQuantiles,
            meanAbsoluteZ: $parameters->modelVersion >= 2 ? $meanAbsoluteZ : [],
            scaleBands: $bands,
        );
    }

    /**
     * @param list<float> $edges
     */
    private static function band(float $scale, array $edges): string
    {
        return match (true) {
            $scale < $edges[0] => 'low',
            $scale < $edges[1] => 'mid',
            default => 'high',
        };
    }

    /**
     * H5: the window scale's out-of-period factors. The same model (without its own calibration) fitted on what was
     * solved 91 days before the cut predicts those 91 days; per result the factor its 50 % and its 80 % window would
     * need to hold it (t = residual ÷ the window's half on its side); raking over the slice levels
     * (calibrationLevels()): a level's factor = the median of its 50 % factors (the 80th percentile of its 80 % ones)
     * after the other levels' factors, its log shrunk n ÷ (n + CALIBRATION_SHRINK). Only what was solved before the cut.
     * A result is used only when the earlier fit scaled it with the same levels as this one.
     *
     * @param list<string> $off
     * @return array{0: array<string, float>, 1: int} factors ("50|level", "80|level"), out-of-period rows
     */
    private function calibrate(GroupResultSet $set, float $cut, float $tau, array $off, int $modelVersion, GroupModelParameters $main): array
    {
        $from = $cut - self::VALIDATION_DAYS * self::DAY;
        $before = 0;
        $count = $set->count();

        for ($i = 0; $i < $count; $i++) {
            if ($set->isPredictable($i) && $set->solved[$i] < $from) {
                $before++;
            }
        }

        if ($before < self::MINIMUM_CALIBRATION_LEVEL) {
            return [[], 0];
        }

        $earlier = $this->fit($set, $from, $tau, array_values(array_unique([...$off, GroupModelParameters::PART_CALIBRATION])), $modelVersion);
        $replay = $this->replay($set, $earlier);
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $centre = $replay->centre[$i];
            $window = $replay->window[$i];
            $kind = $replay->kind[$i];
            $source = $replay->source[$i];

            if ($centre === null || $window === null || $kind === null || $source === null || $set->solved[$i] < $from || $set->solved[$i] >= $cut) {
                continue;
            }

            $error = log($set->seconds[$i]) - $centre;
            $half50 = $error >= 0 ? $window[2] - $centre : $centre - $window[1];
            $half80 = $error >= 0 ? $window[3] - $centre : $centre - $window[0];

            if ($half50 <= 0.0 || $half80 <= 0.0) {
                continue;
            }

            // Only a result the earlier fit scaled with the same levels as this fit: a level the earlier fit had too few
            // results for (a team's experience grows) left its window at the overall scale - its miss would not transfer
            foreach (self::scaleLevels($set, $i, $kind, $source, $replay->experience[$i], $earlier) as $level) {
                if (isset($earlier->scaleFactors[$level]) !== isset($main->scaleFactors[$level])) {
                    continue 2;
                }
            }

            $rows[] = [abs($error) / $half50, abs($error) / $half80, self::calibrationLevels($set, $i, $kind, $source, $replay->experience[$i])];
        }

        unset($replay);
        $factors = [];

        foreach (['50' => [0, 0.5], '80' => [1, 0.8]] as $window => [$column, $target]) {
            $levelCount = $rows !== [] ? count($rows[0][2]) : 0;

            for ($round = 0; $round < self::CALIBRATION_ROUNDS; $round++) {
                for ($dimension = 0; $dimension < $levelCount; $dimension++) {
                    $byLevel = [];

                    foreach ($rows as $row) {
                        $others = 1.0;

                        foreach ($row[2] as $d => $level) {
                            if ($d !== $dimension) {
                                $others *= $factors[$window . '|' . $level] ?? 1.0;
                            }
                        }

                        $byLevel[$row[2][$dimension]][] = $row[$column] / $others;
                    }

                    foreach ($byLevel as $level => $needed) {
                        $n = count($needed);

                        if ($n < self::MINIMUM_CALIBRATION_LEVEL) {
                            continue;
                        }

                        $factor = self::percentile($needed, $target);

                        if ($factor > 0.0) {
                            $factors[$window . '|' . $level] = exp(log($factor) * $n / ($n + self::CALIBRATION_SHRINK));
                        }
                    }
                }
            }
        }

        $factors = array_map(static fn (float $factor): float => round($factor, 6), $factors);
        ksort($factors);

        return [$factors, count($rows)];
    }

    /**
     * The slices the window must hold on (docs/features/pair-team-predictions/README.md "Pass criteria"): kind, the
     * pair/team's experience, unknown members, the difficulty's source, size (5+), at an event - and kind × experience.
     *
     * @return list<string>
     */
    private static function calibrationLevels(GroupResultSet $set, int $i, string $kind, string $source, int $experience): array
    {
        return self::calibrationLevelsOf($set->unknown[$i], $set->members[$i], $set->competition[$i], $kind, $source, $experience);
    }

    /**
     * @return list<string>
     */
    private static function calibrationLevelsOf(int $unknown, int $members, bool $competition, string $kind, string $source, int $experience): array
    {
        return [
            'kind:' . $kind,
            'experience:' . self::experienceBucket($experience),
            'unknown:' . min($unknown, 2),
            'source:' . $source,
            'size:' . min($members, 5),
            'event:' . (int) $competition,
            'kxe:' . $kind . '|' . self::experienceBucket($experience),
        ];
    }

    /**
     * @param list<string> $levels
     * @return list<string>
     */
    private static function prefixed(string $prefix, array $levels): array
    {
        return array_map(static fn (string $level): string => $prefix . $level, $levels);
    }

    /**
     * percentile_cont($quantile)
     *
     * @param list<float> $values
     */
    private static function percentile(array $values, float $quantile): float
    {
        sort($values);
        $last = count($values) - 1;
        $position = $quantile * $last;
        $low = (int) floor($position);
        $high = min($low + 1, $last);

        return $values[$low] + ($values[$high] - $values[$low]) * ($position - $low);
    }

    /**
     * H3: per predictable result, its puzzle's "splits well" evidence strictly before it (by the as-of tuple - never a
     * result of the same moment, like at an event's import): the weight and the sum of the earlier non-event residuals net
     * of the synergy and the centre offsets as of the puzzle's last update (puzzleOffsetOf() fades them) - the result's
     * own net residual, and every puzzle's evidence after the last result (forwardState()).
     *
     * @param list<null|float> $residuals
     * @param list<float> $synergy
     * @param list<int> $experience
     * @return array{0: list<array{0: float, 1: float, 2: float}>, 1: list<null|float>, 2: array<int, array{0: float, 1: float, 2: float}>}
     */
    private function puzzleEvidence(GroupResultSet $set, array $residuals, array $synergy, array $experience, GroupModelParameters $parameters): array
    {
        /** @var array<int, array{0: float, 1: float, 2: float}> $puzzles weight, sum, last update */
        $puzzles = [];
        $states = [];
        $net = [];
        $count = $set->count();
        $applied = 0;

        for ($i = 0; $i < $count; $i++) {
            // Feed every earlier result solved strictly before this one
            while ($applied < $i && ($set->solved[$applied] < $set->solved[$i] || ($set->solved[$applied] === $set->solved[$i] && $set->tracked[$applied] < $set->tracked[$i]))) {
                $this->feedPuzzle($puzzles, $set, $applied++, $residuals, $synergy, $experience, $parameters);
            }

            $residual = $residuals[$i];
            $states[] = $puzzles[$set->puzzle[$i]] ?? [0.0, 0.0, $set->solved[$i]];
            $net[] = $residual !== null ? $residual - $synergy[$i] - self::centreOffset($parameters, $experience[$i], self::logDifficulty($set, $i, $parameters->tau)[1], $set->competition[$i]) : null;
        }

        while ($applied < $count) {
            $this->feedPuzzle($puzzles, $set, $applied++, $residuals, $synergy, $experience, $parameters);
        }

        return [$states, $net, $puzzles];
    }

    /**
     * @param array<int, array{0: float, 1: float, 2: float}> $puzzles
     * @param list<null|float> $residuals
     * @param list<float> $synergy
     * @param list<int> $experience
     */
    private function feedPuzzle(array &$puzzles, GroupResultSet $set, int $j, array $residuals, array $synergy, array $experience, GroupModelParameters $parameters): void
    {
        $residual = $residuals[$j];

        if ($residual === null || $set->competition[$j]) {
            return;
        }

        $halfLife = $parameters->halfLifeDays;
        [$weight, $sum, $last] = $puzzles[$set->puzzle[$j]] ?? [0.0, 0.0, $set->solved[$j]];
        $fade = $halfLife !== null ? 0.5 ** (($set->solved[$j] - $last) / self::DAY / $halfLife) : 1.0;
        $netResidual = $residual - $synergy[$j] - self::centreOffset($parameters, $experience[$j], self::logDifficulty($set, $j, $parameters->tau)[1], false);
        $puzzles[$set->puzzle[$j]] = [$weight * $fade + 1.0, $sum * $fade + $netResidual, $set->solved[$j]];
    }

    /**
     * A puzzle's "splits well" weight and sum faded from its last update to $at
     *
     * @return array{0: float, 1: float}
     */
    private static function fadedPuzzle(float $weight, float $sum, float $last, float $at, null|float $halfLife): array
    {
        $fade = $halfLife !== null && $weight > 0.0 ? 0.5 ** (($at - $last) / self::DAY / $halfLife) : 1.0;

        return [$weight * $fade, $sum * $fade];
    }

    /**
     * H3: the puzzle's "splits well" offset at $at, shrunk toward 0 with the fit's κp.
     */
    public static function puzzleOffsetOf(float $weight, float $sum, float $last, float $at, GroupModelParameters $parameters): float
    {
        [$weight, $sum] = self::fadedPuzzle($weight, $sum, $last, $at, $parameters->halfLifeDays);

        return $weight > 0.0 ? $sum / ($weight + $parameters->puzzleKappa) : 0.0;
    }

    /**
     * The result's level of each window factor: kind, the difficulty's source, unknown members, experience, size (v1:
     * GroupExpectation's 2 / 3 / 4+) - with H5's window levels size 2 / 3 / 4 / 5+ and kind × experience.
     *
     * @return list<string>
     */
    private static function scaleLevels(GroupResultSet $set, int $i, string $kind, string $source, int $experience, GroupModelParameters $parameters): array
    {
        return self::scaleLevelsOf($set->unknown[$i], $set->members[$i], $kind, $source, $experience, $parameters);
    }

    /**
     * @return list<string>
     */
    private static function scaleLevelsOf(int $unknown, int $members, string $kind, string $source, int $experience, GroupModelParameters $parameters): array
    {
        $levels = [
            'kind:' . $kind,
            // A puzzle without any difficulty (no index, no estimate) is scaled like one known from its picture alone,
            // the nearest kind of uncertainty. (A level of its own, tried in v2: fitted narrower than the picture's on
            // the earlier puzzles without one, while out of period - new puzzles without an estimate yet, 16 % of the
            // first tries of Nov-Dec 2026 - they are the hardest: 31-37 % / 53-61 % hits, evaluation.md "H5")
            'source:' . ($source === 'none' ? 'image' : $source),
            'unknown:' . min($unknown, 2),
            'experience:' . self::experienceBucket($experience),
        ];

        if (!$parameters->isOn(GroupModelParameters::PART_WINDOW_LEVELS)) {
            $levels[] = 'size:' . GroupCoordination::sizeGroup($members);

            return $levels;
        }

        // Size 5+ together: 6+ alone had too few results for a level before 2026-10 (a pair's scale then - 37 % / 63 %)
        $levels[] = 'size:' . min($members, 5);
        $levels[] = 'kxe:' . $kind . '|' . self::experienceBucket($experience);

        return $levels;
    }

    /**
     * @param array<int|string, float> $factors
     * @param array<int, string> $levels
     */
    private static function scaleOf(array $factors, array $levels): float
    {
        $scale = 1.0;

        foreach ($levels as $level) {
            $scale *= $factors[$level] ?? 1.0;
        }

        return $scale;
    }

    /**
     * @param null|list<float> $quantiles
     * @return null|array{0: float, 1: float, 2: float, 3: float}
     */
    private static function window(float $centre, null|array $quantiles, float $scale, float $calibration50 = 1.0, float $calibration80 = 1.0): null|array
    {
        if ($quantiles === null || count($quantiles) !== 4) {
            return null;
        }

        $low50 = $centre + $quantiles[1] * $scale * $calibration50;
        $high50 = $centre + $quantiles[2] * $scale * $calibration50;

        // The 80 % window never inside the 50 % one
        return [min($centre + $quantiles[0] * $scale * $calibration80, $low50), $low50, $high50, max($centre + $quantiles[3] * $scale * $calibration80, $high50)];
    }

    private static function eventKey(bool $event): string
    {
        return $event ? 'event' : 'elsewhere';
    }

    /**
     * "size|kind|unknown" - kind 1 / 0 (first try / repeat; v1's keys) or H2's n / s / a
     */
    private static function coordinationKey(int $size, string $flag, int $unknown): string
    {
        return sprintf('%d|%s|%d', $size, $flag, min($unknown, 2));
    }

    /**
     * @param array<int|string, list<float>> $groups
     * @return array<int|string, float>
     */
    private static function medians(array $groups, int $minimum): array
    {
        $medians = [];

        foreach ($groups as $key => $values) {
            if ($values !== [] && count($values) >= $minimum) {
                $medians[$key] = round(self::median($values), 6);
            }
        }

        ksort($medians);

        return $medians;
    }

    /**
     * @param array<int|string, list<float>> $groups
     * @return array<int|string, float>
     */
    private static function shrunkMedians(array $groups): array
    {
        $offsets = [];

        foreach ($groups as $key => $values) {
            if ($values === []) {
                continue;
            }

            $offsets[$key] = round(self::median($values) * count($values) / (count($values) + self::OFFSET_SHRINK), 6);
        }

        ksort($offsets);

        return $offsets;
    }

    /**
     * percentile_cont(0.5); 0 for no values
     *
     * @param list<float> $values
     */
    public static function median(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }

        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);

        return $count % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2.0;
    }

    /**
     * Linear interpolation between the closest ranks (percentile_cont) at QUANTILES
     *
     * @param list<float> $values
     * @return list<float>
     */
    public static function quantiles(array $values): array
    {
        if ($values === []) {
            return [];
        }

        sort($values);
        $last = count($values) - 1;
        $quantiles = [];

        foreach (self::QUANTILES as $quantile) {
            $position = $quantile * $last;
            $low = (int) floor($position);
            $high = min($low + 1, $last);
            $quantiles[] = round($values[$low] + ($values[$high] - $values[$low]) * ($position - $low), 6);
        }

        return $quantiles;
    }

    /**
     * @param null|array<int|string, float> $coordination
     * @param null|array<int|string, float> $baselineCoordination
     * @param null|array<int|string, float> $experienceOffsets
     * @param null|array<int|string, float> $sourceOffsets
     * @param null|array<int|string, float> $eventOffsets
     * @param null|array<int|string, float> $scaleFactors
     * @param null|array<int|string, list<float>> $quantiles
     * @param null|array<int|string, list<float>> $baselineQuantiles
     * @param null|array<string, int|float|string> $summary
     * @param null|array<int|string, list<float>> $coordinationCurve
     * @param null|array<int|string, float> $calibration
     * @param null|array<int|string, float> $meanAbsoluteZ
     * @param null|list<float> $scaleBands
     */
    private static function with(
        GroupModelParameters $parameters,
        null|array $coordination = null,
        null|array $baselineCoordination = null,
        null|float $kappaKnown = null,
        null|float $kappaUnknown = null,
        null|float $halfLifeDays = null,
        null|array $experienceOffsets = null,
        null|array $sourceOffsets = null,
        null|array $eventOffsets = null,
        null|float $repeatLogRatio = null,
        null|array $scaleFactors = null,
        null|array $quantiles = null,
        null|array $baselineQuantiles = null,
        null|array $summary = null,
        null|float $puzzleKappa = null,
        null|array $coordinationCurve = null,
        null|array $calibration = null,
        null|array $meanAbsoluteZ = null,
        null|array $scaleBands = null,
    ): GroupModelParameters {
        return new GroupModelParameters(
            modelVersion: $parameters->modelVersion,
            tau: $parameters->tau,
            off: $parameters->off,
            coordination: $coordination ?? $parameters->coordination,
            kappaKnown: $kappaKnown ?? $parameters->kappaKnown,
            kappaUnknown: $kappaUnknown ?? $parameters->kappaUnknown,
            halfLifeDays: $halfLifeDays ?? $parameters->halfLifeDays,
            memberKappa: $parameters->memberKappa,
            experienceOffsets: $experienceOffsets ?? $parameters->experienceOffsets,
            sourceOffsets: $sourceOffsets ?? $parameters->sourceOffsets,
            eventOffsets: $eventOffsets ?? $parameters->eventOffsets,
            repeatLogRatio: $repeatLogRatio ?? $parameters->repeatLogRatio,
            scaleFactors: $scaleFactors ?? $parameters->scaleFactors,
            quantiles: $quantiles ?? $parameters->quantiles,
            baselineCoordination: $baselineCoordination ?? $parameters->baselineCoordination,
            baselineQuantiles: $baselineQuantiles ?? $parameters->baselineQuantiles,
            summary: $summary ?? $parameters->summary,
            puzzleKappa: $puzzleKappa ?? $parameters->puzzleKappa,
            coordinationCurve: $coordinationCurve ?? $parameters->coordinationCurve,
            calibration: $calibration ?? $parameters->calibration,
            meanAbsoluteZ: $meanAbsoluteZ ?? $parameters->meanAbsoluteZ,
            scaleBands: $scaleBands ?? $parameters->scaleBands,
            correction: $parameters->correction,
        );
    }

    /**
     * The same parameters as another version, with other parts off and another correction (null = none).
     *
     * @param list<string> $off
     */
    private static function relabel(GroupModelParameters $parameters, int $modelVersion, array $off, null|GroupCorrection $correction): GroupModelParameters
    {
        return new GroupModelParameters(
            $modelVersion,
            $parameters->tau,
            $off,
            $parameters->coordination,
            $parameters->kappaKnown,
            $parameters->kappaUnknown,
            $parameters->halfLifeDays,
            $parameters->memberKappa,
            $parameters->experienceOffsets,
            $parameters->sourceOffsets,
            $parameters->eventOffsets,
            $parameters->repeatLogRatio,
            $parameters->scaleFactors,
            $parameters->quantiles,
            $parameters->baselineCoordination,
            $parameters->baselineQuantiles,
            $parameters->summary,
            $parameters->puzzleKappa,
            $parameters->coordinationCurve,
            $parameters->calibration,
            $parameters->meanAbsoluteZ,
            $parameters->scaleBands,
            $correction,
        );
    }
}
