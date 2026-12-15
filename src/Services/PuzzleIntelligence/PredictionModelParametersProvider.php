<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use JsonException;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Value\CandidateModelParameters;
use SpeedPuzzling\Web\Value\OwnRecordModel;
use SpeedPuzzling\Web\Value\PredictionModelParameters;
use SpeedPuzzling\Web\Value\UsualChangeModel;

/**
 * The fitted parameters of the current model version (prediction_model_fit), defaults before the first fit. The
 * read paths of the site take them in a statement they run anyway (SQL as a scalar subquery, :modelVersion =
 * TimePredictionCalculator::MODEL_VERSION) - no query of their own; the batch and the reconstructor ask current().
 */
readonly final class PredictionModelParametersProvider
{
    public const string SQL = 'SELECT parameters FROM prediction_model_fit WHERE model_version = :modelVersion';

    /** The candidate model's fit (v4, never shown) - a scalar subquery like SQL, :candidateModelVersion */
    public const string CANDIDATE_SQL = 'SELECT parameters FROM prediction_model_fit WHERE model_version = :candidateModelVersion';

    /**
     * v12's fit (OwnRecordModel, :ownRecordVersion) - a row of its own, written by its own step after the candidate's
     * (OwnRecordRecalculator). It counts only while the candidate's fit carries what v12 is built on (v8's repeat model,
     * v10's correction, v11's refinement) - the one definition of "v12 is fitted" for every reader, the add and the backfill.
     */
    public const string OWN_RECORD_FROM = "FROM prediction_model_fit own_record
        WHERE own_record.model_version = :ownRecordVersion
            AND jsonb_typeof(own_record.parameters->'first_try') = 'object'
            AND jsonb_typeof(own_record.parameters->'repeat') = 'object'
            AND EXISTS (
                SELECT 1 FROM prediction_model_fit built_on
                WHERE built_on.model_version = :ownRecordBaseVersion
                    AND jsonb_typeof(built_on.parameters->'repeat_skill') = 'object'
                    AND jsonb_typeof(built_on.parameters->'repeat_correction_v10') = 'object'
                    AND jsonb_typeof(built_on.parameters->'repeat_refinement') = 'object'
            )";
    public const string OWN_RECORD_SQL = 'SELECT own_record.parameters ' . self::OWN_RECORD_FROM;
    public const array OWN_RECORD_PARAMS = [
        'ownRecordVersion' => CandidatePredictionCalculator::OWN_RECORD_VERSION,
        'ownRecordBaseVersion' => CandidatePredictionCalculator::MODEL_VERSION,
    ];

    /**
     * v13's fit (UsualChangeModel, :usualChangeVersion) - a row of its own, written by its own step after v12's
     * (UsualChangeRecalculator). It counts only while v12 is fitted, whose repeats it moves.
     */
    public const string USUAL_CHANGE_FROM = "FROM prediction_model_fit usual_change
        WHERE usual_change.model_version = :usualChangeVersion
            AND jsonb_typeof(usual_change.parameters->'coefficients') = 'object'
            AND EXISTS (SELECT 1 " . self::OWN_RECORD_FROM . ')';
    public const string USUAL_CHANGE_SQL = 'SELECT usual_change.parameters ' . self::USUAL_CHANGE_FROM;
    public const array USUAL_CHANGE_PARAMS = ['usualChangeVersion' => CandidatePredictionCalculator::USUAL_CHANGE_VERSION, ...self::OWN_RECORD_PARAMS];

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * When the current model version was last fitted (myspeedpuzzling:fit-prediction-model); null = never - its
     * predictions then run on the defaults without priors, and the backfill writes no side-by-side rows of them.
     */
    public function fittedAt(): null|DateTimeImmutable
    {
        /** @var false|null|string $fittedAt */
        $fittedAt = $this->connection->fetchOne(
            'SELECT fitted_at FROM prediction_model_fit WHERE model_version = :modelVersion',
            ['modelVersion' => TimePredictionCalculator::MODEL_VERSION],
        );

        return is_string($fittedAt) ? new DateTimeImmutable($fittedAt) : null;
    }

    public function current(): PredictionModelParameters
    {
        /** @var false|null|string $json */
        $json = $this->connection->fetchOne(self::SQL, ['modelVersion' => TimePredictionCalculator::MODEL_VERSION]);

        return self::fromJson(is_string($json) ? $json : null);
    }

    /**
     * When the candidate model was last fitted; null = never - then nothing writes candidate rows.
     */
    public function candidateFittedAt(): null|DateTimeImmutable
    {
        /** @var false|null|string $fittedAt */
        $fittedAt = $this->connection->fetchOne(
            'SELECT fitted_at FROM prediction_model_fit WHERE model_version = :modelVersion',
            ['modelVersion' => CandidatePredictionCalculator::MODEL_VERSION],
        );

        return is_string($fittedAt) ? new DateTimeImmutable($fittedAt) : null;
    }

    /**
     * When the candidate was last fitted, whether that fit carries the v8 repeat model, v9's correction, v10's and v11's
     * refinement, and when v12 and v13 were last fitted on top of it (null = not) - one statement (the reconstruction scope's);
     * null = never fitted.
     *
     * @return null|array{0: DateTimeImmutable, 1: bool, 2: bool, 3: bool, 4: bool, 5: null|DateTimeImmutable, 6: null|DateTimeImmutable}
     */
    public function candidateFit(): null|array
    {
        /** @var array{fitted_at: string, skill: bool|null, corrected: bool|null, player_corrected: bool|null, refined: bool|null, own_record_fitted_at: null|string, usual_change_fitted_at: null|string}|false $row */
        $row = $this->connection->fetchAssociative(
            "SELECT fitted_at, jsonb_typeof(parameters->'repeat_skill') = 'object' AS skill, jsonb_typeof(parameters->'repeat_correction') = 'object' AS corrected, jsonb_typeof(parameters->'repeat_correction_v10') = 'object' AS player_corrected, jsonb_typeof(parameters->'repeat_refinement') = 'object' AS refined, (SELECT own_record.fitted_at " . self::OWN_RECORD_FROM . ') AS own_record_fitted_at, (SELECT usual_change.fitted_at ' . self::USUAL_CHANGE_FROM . ') AS usual_change_fitted_at FROM prediction_model_fit WHERE model_version = :modelVersion',
            ['modelVersion' => CandidatePredictionCalculator::MODEL_VERSION, ...self::USUAL_CHANGE_PARAMS],
        );

        return $row !== false ? [new DateTimeImmutable($row['fitted_at']), $row['skill'] === true, $row['corrected'] === true, $row['player_corrected'] === true, $row['refined'] === true, $row['own_record_fitted_at'] !== null ? new DateTimeImmutable($row['own_record_fitted_at']) : null, $row['usual_change_fitted_at'] !== null ? new DateTimeImmutable($row['usual_change_fitted_at']) : null] : null;
    }

    /**
     * Whether the candidate's fit carries v9's correction (CandidateModelParameters::$repeatCorrection) with v8's repeat
     * model - only then are v9 repeat rows written.
     */
    public function candidateHasCorrectedRepeats(): bool
    {
        return $this->connection->fetchOne(
            "SELECT jsonb_typeof(parameters->'repeat_skill') = 'object' AND jsonb_typeof(parameters->'repeat_correction') = 'object' FROM prediction_model_fit WHERE model_version = :modelVersion",
            ['modelVersion' => CandidatePredictionCalculator::MODEL_VERSION],
        ) === true;
    }

    /**
     * Whether the candidate's fit carries v10's correction (CandidateModelParameters::$repeatCorrectionV10) with v8's
     * repeat model - only then are v10 repeat rows written.
     */
    public function candidateHasPlayerCorrectedRepeats(): bool
    {
        return $this->connection->fetchOne(
            "SELECT jsonb_typeof(parameters->'repeat_skill') = 'object' AND jsonb_typeof(parameters->'repeat_correction_v10') = 'object' FROM prediction_model_fit WHERE model_version = :modelVersion",
            ['modelVersion' => CandidatePredictionCalculator::MODEL_VERSION],
        ) === true;
    }

    /**
     * Whether the candidate's fit carries v11's refinement (CandidateModelParameters::$repeatRefinement) with v10's
     * correction and v8's repeat model - only then are v11 repeat rows written.
     */
    public function candidateHasRefinedRepeats(): bool
    {
        return $this->connection->fetchOne(
            "SELECT jsonb_typeof(parameters->'repeat_skill') = 'object' AND jsonb_typeof(parameters->'repeat_correction_v10') = 'object' AND jsonb_typeof(parameters->'repeat_refinement') = 'object' FROM prediction_model_fit WHERE model_version = :modelVersion",
            ['modelVersion' => CandidatePredictionCalculator::MODEL_VERSION],
        ) === true;
    }

    public function ownRecord(): null|OwnRecordModel
    {
        /** @var false|null|string $json */
        $json = $this->connection->fetchOne(self::OWN_RECORD_SQL, self::OWN_RECORD_PARAMS);

        return self::ownRecordFromJson(is_string($json) ? $json : null);
    }

    /**
     * When v12 was last fitted; null = never, or the candidate's fit lost what it is built on - then no v12 rows.
     */
    public function ownRecordFittedAt(): null|DateTimeImmutable
    {
        /** @var false|null|string $fittedAt */
        $fittedAt = $this->connection->fetchOne('SELECT own_record.fitted_at ' . self::OWN_RECORD_FROM, self::OWN_RECORD_PARAMS);

        return is_string($fittedAt) ? new DateTimeImmutable($fittedAt) : null;
    }

    public function usualChange(): null|UsualChangeModel
    {
        /** @var false|null|string $json */
        $json = $this->connection->fetchOne(self::USUAL_CHANGE_SQL, self::USUAL_CHANGE_PARAMS);

        return self::usualChangeFromJson(is_string($json) ? $json : null);
    }

    /**
     * When v13 was last fitted; null = never, or v12's fit is gone - then no v13 rows.
     */
    public function usualChangeFittedAt(): null|DateTimeImmutable
    {
        /** @var false|null|string $fittedAt */
        $fittedAt = $this->connection->fetchOne('SELECT usual_change.fitted_at ' . self::USUAL_CHANGE_FROM, self::USUAL_CHANGE_PARAMS);

        return is_string($fittedAt) ? new DateTimeImmutable($fittedAt) : null;
    }

    /**
     * Whether the candidate's fit carries the v8 repeat model (CandidateModelParameters::$repeatSkill) - only then are
     * v8 repeat rows written (a fit from before it has none to compute them with).
     */
    public function candidateHasSkillRepeats(): bool
    {
        return $this->connection->fetchOne(
            "SELECT jsonb_typeof(parameters->'repeat_skill') = 'object' FROM prediction_model_fit WHERE model_version = :modelVersion",
            ['modelVersion' => CandidatePredictionCalculator::MODEL_VERSION],
        ) === true;
    }

    /**
     * The candidate model's fit (CandidatePredictionCalculator::MODEL_VERSION); null = never fitted - then nothing
     * writes candidate rows.
     */
    public function candidate(): null|CandidateModelParameters
    {
        /** @var false|null|string $json */
        $json = $this->connection->fetchOne(self::CANDIDATE_SQL, ['candidateModelVersion' => CandidatePredictionCalculator::MODEL_VERSION]);

        return self::candidateFromJson(is_string($json) ? $json : null);
    }

    public static function candidateFromJson(null|string $json): null|CandidateModelParameters
    {
        if ($json === null) {
            return null;
        }

        try {
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) ? CandidateModelParameters::fromArray($data) : null;
    }

    /**
     * v12's fit from OWN_RECORD_SQL's column; null = none, or incomplete (OwnRecordModel::fromArray() is all or nothing).
     */
    public static function ownRecordFromJson(null|string $json): null|OwnRecordModel
    {
        if ($json === null) {
            return null;
        }

        try {
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) ? OwnRecordModel::fromArray($data) : null;
    }

    /**
     * v13's fit from USUAL_CHANGE_SQL's column; null = none, or incomplete (UsualChangeModel::fromArray() is all or nothing).
     */
    public static function usualChangeFromJson(null|string $json): null|UsualChangeModel
    {
        if ($json === null) {
            return null;
        }

        try {
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) ? UsualChangeModel::fromArray($data) : null;
    }

    public static function fromJson(null|string $json): PredictionModelParameters
    {
        if ($json === null) {
            return PredictionModelParameters::defaults();
        }

        try {
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return PredictionModelParameters::defaults();
        }

        return is_array($data) ? PredictionModelParameters::fromArray($data) : PredictionModelParameters::defaults();
    }
}
