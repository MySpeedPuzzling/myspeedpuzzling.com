<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;

/**
 * Which model makes the SHOWN prediction (docs/features/puzzle-intelligence/README.md "Step 8", "The shown model switch";
 * env PREDICTION_SHOWN_MODEL, docs/features/feature_flags.md): `v3` = the statistical model (TimePredictionCalculator,
 * the default), `v7` = the candidate model (CandidatePredictionCalculator, model version 7), `v8` = the candidate whose
 * repeats account for the skill change and the forgetting since the last attempt (README "Candidate v8") - its first
 * tries are v7's, so they are stored and labelled as v7's; only its repeats are version 8 -, `v9` = v8 whose repeats are
 * corrected by explicit terms (README "Candidate v9": earlier attempts, days since, the player's solo and pair / team
 * volume, the window bucket, the brand; repeats version 9, first tries v7's), `v10` and `v11` = v9's and v10's repeats one
 * step further (README "Candidate v10", "Candidate v11"), `v12` = v11's repeats and v7's first tries with the player's own
 * record, both version 12 (README "Candidate v12"), `v13` = v12 whose repeats are moved by how the player's times usually
 * change, version 13 - its first tries are v12's (README "Candidate v13") - on the puzzle page, the
 * bulk readers (collections, the Picker and its SQL twin, API v1), the add-time recap, the live and reconstructed shown
 * columns of puzzle_solving_time, the calibration report and the personal estimates. Both models keep being computed
 * side by side (solving_time_prediction), so switching back is instant: nothing is migrated.
 *
 * What a shown prediction rests on is on its row: prediction_model_version = the version of the model that made it
 * (3, 7, 8 for a v8 repeat … 13 - versionOf()) - the statistical model's version stays 3 whatever is shown (its side rows,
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
    case V9 = 'v9';
    case V10 = 'v10';
    case V11 = 'v11';
    case V12 = 'v12';
    case V13 = 'v13';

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
     * The version of a repeat V9 shows (CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION, pinned equal by
     * ShownModelV9Test): v8's repeat corrected by explicit terms (README "Candidate v9") - its first tries stay
     * CANDIDATE_VERSION.
     */
    public const int CORRECTED_REPEAT_VERSION = 9;

    /**
     * The version of a repeat V10 shows (CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION, pinned equal by
     * ShownModelV10Test): v9's correction with the player's own recent miss and miss after long breaks (README
     * "Candidate v10") - its first tries stay CANDIDATE_VERSION.
     */
    public const int PLAYER_CORRECTED_REPEAT_VERSION = 10;

    /**
     * The version of a repeat V11 shows (CandidatePredictionCalculator::REFINED_REPEAT_VERSION, pinned equal by
     * ShownModelV11Test): v10's repeat moved once more by terms per gap group (README "Candidate v11") - its first tries
     * stay CANDIDATE_VERSION.
     */
    public const int REFINED_REPEAT_VERSION = 11;

    /**
     * The version of everything V12 shows (CandidatePredictionCalculator::OWN_RECORD_VERSION, pinned equal by
     * ShownModelV12Test): v11's repeat and v7's first try with the player's own record (README "Candidate v12"). Unlike
     * v8 - v11 its first tries carry it too - a 7 stays what it always was, v7's own numbers. What v12 has nothing of its
     * own for (an unboxed solve) shows v11's rule, labelled as that.
     */
    public const int OWN_RECORD_VERSION = 12;

    /**
     * The version of a repeat V13 shows (CandidatePredictionCalculator::USUAL_CHANGE_VERSION, pinned equal by
     * ShownModelV13Test): v12's repeat moved by the player's usual change (README "Candidate v13") - its first tries stay
     * OWN_RECORD_VERSION.
     */
    public const int USUAL_CHANGE_VERSION = 13;

    /**
     * Every version a shown candidate prediction can carry: a reader that must tell a candidate's shown prediction from
     * the statistical model's (the repeats' residuals, the time verification's scan) asks for all of them.
     */
    public const array CANDIDATE_VERSIONS = [self::CANDIDATE_VERSION, self::REPEAT_SKILL_VERSION, self::CORRECTED_REPEAT_VERSION, self::PLAYER_CORRECTED_REPEAT_VERSION, self::REFINED_REPEAT_VERSION, self::OWN_RECORD_VERSION, self::USUAL_CHANGE_VERSION];

    /**
     * The versions that count the time since the player's last solve of the puzzle explicitly (RepeatSkillModel's gap
     * term, which v9 keeps): only their cards say that the break was taken into account. A new repeat model joins it.
     */
    public const array BREAK_COUNTING_VERSIONS = [self::REPEAT_SKILL_VERSION, self::CORRECTED_REPEAT_VERSION, self::PLAYER_CORRECTED_REPEAT_VERSION, self::REFINED_REPEAT_VERSION, self::OWN_RECORD_VERSION, self::USUAL_CHANGE_VERSION];

    /**
     * The versions that count the time since the player's last result of any kind (OwnRecord::breaks()): only their cards
     * say that time away from puzzling makes us less sure (PuzzlingBreak).
     */
    public const array AWAY_COUNTING_VERSIONS = [self::OWN_RECORD_VERSION, self::USUAL_CHANGE_VERSION];

    /**
     * The versions whose first tries are moved by the player's taste (CandidatePredictionCalculator::taste()) - v7's, and
     * v12's, which are v7's with another width.
     */
    public const array TASTE_VERSIONS = [self::CANDIDATE_VERSION, self::OWN_RECORD_VERSION];

    public static function fromSetting(null|string $setting): self
    {
        return self::tryFrom(strtolower(trim((string) $setting))) ?? self::V3;
    }

    /**
     * The model that actually makes the shown predictions: the candidate (V7 / V8) only while it is the shown one AND
     * fitted - before its first fit the statistical model stands in (and its rows say so by their version); V8 only once
     * the candidate's fit carries its repeat model - before that (the deploy, until the first fit with it) V7 stands in;
     * V9 only once it also carries v9's correction (RepeatCorrectionModel) - V8 (or V7) before; V10 once it carries v10's
     * correction (the readers compute it without v9's) - V9 (or V8, V7) before; V11 only once it carries v10's correction and
     * v11's refinement of it (RepeatRefinementModel) - V10 (or V9, V8, V7) before; V12 only once v12 has a fit of its own on
     * top of that (PredictionModelParametersProvider::OWN_RECORD_SQL) - V11 before; V13 only once it has its own fit on top of v12's (USUAL_CHANGE_SQL) - V12 before.
     */
    public function effective(bool $candidateFitted, bool $skillRepeatsFitted = true, bool $correctedRepeatsFitted = true, bool $playerCorrectedRepeatsFitted = true, bool $refinedRepeatsFitted = true, bool $ownRecordFitted = true, bool $usualChangeFitted = true): self
    {
        return match (true) {
            $this->isCandidate() === false || $candidateFitted === false => self::V3,
            $this->repeatsAccountForSkill() && $skillRepeatsFitted === false => self::V7,
            $this->hasOwnRecord() && $playerCorrectedRepeatsFitted && $refinedRepeatsFitted && $ownRecordFitted => $this->hasUsualChange() && $usualChangeFitted ? self::V13 : self::V12,
            $this->repeatsAreRefined() && $playerCorrectedRepeatsFitted && $refinedRepeatsFitted => self::V11,
            $this->repeatsHavePlayerTerms() && $playerCorrectedRepeatsFitted => self::V10,
            $this->repeatsAreCorrected() && $correctedRepeatsFitted === false => self::V8,
            $this->repeatsHavePlayerTerms() => self::V9,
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
        return $this === self::V8 || $this->repeatsAreCorrected();
    }

    /**
     * Whether its repeats are corrected by explicit terms (RepeatCorrectionModel): v9's, or v10's (v9's terms and the
     * player's own) and v11's, which moves v10's - each shows the one before where it has none of its own.
     */
    public function repeatsAreCorrected(): bool
    {
        return $this === self::V9 || $this->repeatsHavePlayerTerms();
    }

    /**
     * Whether its repeats carry the player's own terms (v10's correction, README "Candidate v10") - v11's build on them.
     */
    public function repeatsHavePlayerTerms(): bool
    {
        return $this === self::V10 || $this->repeatsAreRefined();
    }

    /**
     * Whether its repeats are v10's moved by the terms per gap group (RepeatRefinementModel, README "Candidate v11") -
     * v12's are built on them.
     */
    public function repeatsAreRefined(): bool
    {
        return $this === self::V11 || $this->hasOwnRecord();
    }

    /**
     * Whether the player's own record moves its repeats and its ranges, a first try's too (OwnRecordModel, README
     * "Candidate v12").
     */
    public function hasOwnRecord(): bool
    {
        return $this === self::V12 || $this->hasUsualChange();
    }

    /**
     * Whether its repeats are v12's moved by how the player's times usually change (UsualChangeModel, README "Candidate v13").
     */
    public function hasUsualChange(): bool
    {
        return $this === self::V13;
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
            self::V9 => $repeat ? self::CORRECTED_REPEAT_VERSION : self::CANDIDATE_VERSION,
            self::V10 => $repeat ? self::PLAYER_CORRECTED_REPEAT_VERSION : self::CANDIDATE_VERSION,
            self::V11 => $repeat ? self::REFINED_REPEAT_VERSION : self::CANDIDATE_VERSION,
            self::V12 => self::OWN_RECORD_VERSION,
            self::V13 => $repeat ? self::USUAL_CHANGE_VERSION : self::OWN_RECORD_VERSION,
        };
    }

    /**
     * SQL: the side-by-side rows (of this model's predictor) whose predictions this model shows - v8: its own repeat rows
     * (version 8) and v7's first-try rows, and v7's repeat row where the time has no predictable v8 one (v8 shows v7's
     * then - PredictionsSideBySide::shown(), a fit without the v8 repeat model); v9: its own repeat rows (version 9), v8's
     * where the time has no predictable v9 one, v7's (first tries, and repeats with neither); v10: its own repeat rows
     * (version 10), then v9's, v8's, v7's the same way; v11: its own (version 11), then v10's and so on; v12: its own (version
     * 12, first tries too), v11's whole rule where the time has no predictable one; v13: its own repeat rows (version 13), v12's whole rule elsewhere; the others: their one version.
     */
    public function shownRowsSql(string $rowAlias): string
    {
        $predictable = static fn (string $alias, int $version): string => sprintf(
            'EXISTS (SELECT 1 FROM solving_time_prediction %1$s WHERE %1$s.time_id = %2$s.time_id AND %1$s.predictor = %2$s.predictor AND %1$s.model_version = %3$d AND %1$s.predictable = true)',
            $alias,
            $rowAlias,
            $version,
        );

        return match ($this) {
            self::V13 => sprintf('(%s.model_version = %d OR (NOT %s AND %s))', $rowAlias, self::USUAL_CHANGE_VERSION, $predictable('usual_row', self::USUAL_CHANGE_VERSION), self::V12->shownRowsSql($rowAlias)),
            self::V12 => sprintf('(%s.model_version = %d OR (NOT %s AND %s))', $rowAlias, self::OWN_RECORD_VERSION, $predictable('own_row', self::OWN_RECORD_VERSION), self::V11->shownRowsSql($rowAlias)),
            self::V11 => sprintf(
                "(%1\$s.model_version = %2\$d OR (%1\$s.model_version = %3\$d AND NOT %7\$s) OR (%1\$s.model_version = %4\$d AND NOT %7\$s AND NOT %8\$s) OR (%1\$s.model_version = %5\$d AND NOT %7\$s AND NOT %8\$s AND NOT %9\$s) OR (%1\$s.model_version = %6\$d AND (%1\$s.method IS DISTINCT FROM 'personal' OR (NOT %7\$s AND NOT %8\$s AND NOT %9\$s AND NOT %10\$s))))",
                $rowAlias,
                self::REFINED_REPEAT_VERSION,
                self::PLAYER_CORRECTED_REPEAT_VERSION,
                self::CORRECTED_REPEAT_VERSION,
                self::REPEAT_SKILL_VERSION,
                self::CANDIDATE_VERSION,
                $predictable('refined_row', self::REFINED_REPEAT_VERSION),
                $predictable('player_row', self::PLAYER_CORRECTED_REPEAT_VERSION),
                $predictable('corrected_row', self::CORRECTED_REPEAT_VERSION),
                $predictable('skill_row', self::REPEAT_SKILL_VERSION),
            ),
            self::V10 => sprintf(
                "(%1\$s.model_version = %2\$d OR (%1\$s.model_version = %3\$d AND NOT %6\$s) OR (%1\$s.model_version = %4\$d AND NOT %6\$s AND NOT %7\$s) OR (%1\$s.model_version = %5\$d AND (%1\$s.method IS DISTINCT FROM 'personal' OR (NOT %6\$s AND NOT %7\$s AND NOT %8\$s))))",
                $rowAlias,
                self::PLAYER_CORRECTED_REPEAT_VERSION,
                self::CORRECTED_REPEAT_VERSION,
                self::REPEAT_SKILL_VERSION,
                self::CANDIDATE_VERSION,
                $predictable('player_row', self::PLAYER_CORRECTED_REPEAT_VERSION),
                $predictable('corrected_row', self::CORRECTED_REPEAT_VERSION),
                $predictable('skill_row', self::REPEAT_SKILL_VERSION),
            ),
            self::V9 => sprintf(
                "(%1\$s.model_version = %2\$d OR (%1\$s.model_version = %3\$d AND NOT %5\$s) OR (%1\$s.model_version = %4\$d AND (%1\$s.method IS DISTINCT FROM 'personal' OR (NOT %5\$s AND NOT %6\$s))))",
                $rowAlias,
                self::CORRECTED_REPEAT_VERSION,
                self::REPEAT_SKILL_VERSION,
                self::CANDIDATE_VERSION,
                $predictable('corrected_row', self::CORRECTED_REPEAT_VERSION),
                $predictable('skill_row', self::REPEAT_SKILL_VERSION),
            ),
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
