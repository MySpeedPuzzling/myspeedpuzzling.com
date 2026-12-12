<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;

/**
 * Which model makes the SHOWN prediction (docs/features/puzzle-intelligence/README.md "Step 8", "The shown model switch";
 * env PREDICTION_SHOWN_MODEL, docs/features/feature_flags.md): `v3` = the statistical model (TimePredictionCalculator,
 * the default), `v7` = the candidate model (CandidatePredictionCalculator, model version 7), `v8` = the candidate whose
 * repeats account for the skill change and the forgetting since the last attempt (README "Candidate v8") - its first
 * tries are v7's, so they are stored and labelled as v7's; only its repeats are version 8 - on the puzzle page, the
 * bulk readers (collections, the Picker and its SQL twin, API v1), the add-time recap, the live and reconstructed shown
 * columns of puzzle_solving_time, the calibration report and the personal estimates. Both models keep being computed
 * side by side (solving_time_prediction), so switching back is instant: nothing is migrated.
 *
 * What a shown prediction rests on is on its row: prediction_model_version = the version of the model that made it
 * (3, 7, or 8 for a v8 repeat - versionOf()) - the statistical model's version stays 3 whatever is shown (its side rows,
 * its fit, the image gates). The
 * time verification never follows the switch: it reads the statistical model's predictions (the form check asks for
 * V3, the scan the statistical side row of a time whose shown prediction is a candidate one).
 *
 * An unknown setting falls back to V3 - the shown numbers of before the switch existed.
 */
enum ShownPredictionModel: string
{
    case V3 = 'v3';
    case V7 = 'v7';
    case V8 = 'v8';

    /**
     * The candidate model version V7 shows (CandidatePredictionCalculator::MODEL_VERSION - pinned equal by
     * ShownPredictionModelTest: a candidate bump must decide whether the shown switch follows). The statistical model's
     * MODEL_VERSION must never take this value - a shown row's version tells the two apart.
     */
    public const int CANDIDATE_VERSION = 7;

    /**
     * The version of a repeat V8 shows (CandidatePredictionCalculator::REPEAT_SKILL_VERSION, pinned equal by
     * ShownModelV8Test) - its first tries stay CANDIDATE_VERSION.
     */
    public const int REPEAT_SKILL_VERSION = 8;

    /**
     * Every version a shown candidate prediction can carry: a reader that must tell a candidate's shown prediction from
     * the statistical model's (the repeats' residuals, the time verification's scan) asks for all of them.
     */
    public const array CANDIDATE_VERSIONS = [self::CANDIDATE_VERSION, self::REPEAT_SKILL_VERSION];

    public static function fromSetting(null|string $setting): self
    {
        return self::tryFrom(strtolower(trim((string) $setting))) ?? self::V3;
    }

    /**
     * The model that actually makes the shown predictions: the candidate (V7 / V8) only while it is the shown one AND
     * fitted - before its first fit the statistical model stands in (and its rows say so by their version); V8 only once
     * the candidate's fit carries its repeat model - before that (the deploy, until the first fit with it) V7 stands in.
     */
    public function effective(bool $candidateFitted, bool $skillRepeatsFitted = true): self
    {
        return match (true) {
            $this->isCandidate() === false || $candidateFitted === false => self::V3,
            $this === self::V8 && $skillRepeatsFitted === false => self::V7,
            default => $this,
        };
    }

    public function isCandidate(): bool
    {
        return $this !== self::V3;
    }

    /**
     * Whether its repeats are the candidate's v8 ones (skill change and forgetting) - else v7's (or the statistical
     * model's).
     */
    public function repeatsAccountForSkill(): bool
    {
        return $this === self::V8;
    }

    /**
     * prediction_model_version of a shown prediction this model makes of a first try / a repeat
     */
    public function versionOf(bool $repeat): int
    {
        return match ($this) {
            self::V3 => TimePredictionCalculator::MODEL_VERSION,
            self::V7 => self::CANDIDATE_VERSION,
            self::V8 => $repeat ? self::REPEAT_SKILL_VERSION : self::CANDIDATE_VERSION,
        };
    }

    /**
     * SQL: the side-by-side rows (of this model's predictor) whose predictions this model shows - v8: its own repeat rows
     * (version 8) and v7's first-try rows, and v7's repeat row where the time has no predictable v8 one (v8 shows v7's
     * then - PredictionsSideBySide::shown(), a fit without the v8 repeat model); the others: their one version.
     */
    public function shownRowsSql(string $rowAlias): string
    {
        return match ($this) {
            self::V8 => sprintf(
                "(%1\$s.model_version = %2\$d OR (%1\$s.model_version = %3\$d AND (%1\$s.method IS DISTINCT FROM 'personal' OR NOT EXISTS (SELECT 1 FROM solving_time_prediction skill_row WHERE skill_row.time_id = %1\$s.time_id AND skill_row.predictor = %1\$s.predictor AND skill_row.model_version = %2\$d AND skill_row.predictable = true))))",
                $rowAlias,
                self::REPEAT_SKILL_VERSION,
                self::CANDIDATE_VERSION,
            ),
            default => sprintf('%s.model_version = %d', $rowAlias, $this->versionOf(false)),
        };
    }

    /**
     * SQL: whether a time's shown prediction is a candidate one (any candidate version).
     */
    public static function candidateShownSql(string $timeAlias): string
    {
        return sprintf('%s.prediction_model_version IN (%s)', $timeAlias, implode(', ', self::CANDIDATE_VERSIONS));
    }

    /**
     * The side-by-side predictor whose rows are this model's (solving_time_prediction.predictor)
     */
    public function predictor(): PredictorKind
    {
        return $this->isCandidate() ? PredictorKind::Candidate : PredictorKind::Statistical;
    }

    /**
     * SQL: the model version of the statistical side row that holds what the statistical model said about a time - the
     * time's own shown version, unless the shown prediction is a candidate one (then the statistical model's current
     * version, written next to it). For readers that must keep reading the statistical model whatever is shown (the
     * time verification's scan, the repeats' residuals): on rows with a statistical shown prediction it is the column
     * itself, so their SQL results do not change.
     */
    public static function statisticalVersionSql(string $timeAlias): string
    {
        return sprintf(
            'CASE WHEN %1$s THEN %2$d ELSE %3$s.prediction_model_version END',
            self::candidateShownSql($timeAlias),
            TimePredictionCalculator::MODEL_VERSION,
            $timeAlias,
        );
    }
}
