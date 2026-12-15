<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Value\PredictorKind;
use SpeedPuzzling\Web\Value\TimePredictionMethod;

/**
 * Which stored rows v12 rests on (README "Candidate v12") - the one definition for the daily fit, the live readers and the
 * reconstruction: a boxed, not suspicious solo time with seconds and its predictable base row - v7's of a first try (its row
 * is not personal), v11's of a repeat. The shown prediction is never read: what v12 learns from does not depend on which
 * model was on the page.
 */
final class OwnRecordSql
{
    /**
     * Whether a time's result counts as one the player learned our misses from.
     */
    public static function countsAsResult(string $timeAlias): string
    {
        return "{$timeAlias}.puzzling_type = 'solo' AND {$timeAlias}.suspicious = false AND {$timeAlias}.unboxed = false AND {$timeAlias}.seconds_to_solve > 0";
    }

    /**
     * Whether the side-by-side row $rowAlias is the base of a first try / a repeat.
     */
    public static function isBase(string $rowAlias, bool $repeat): string
    {
        return sprintf(
            "%1\$s.predictor = '%2\$s' AND %1\$s.model_version = %3\$d AND %1\$s.predictable = true AND %1\$s.method = '%4\$s'",
            $rowAlias,
            PredictorKind::Candidate->value,
            $repeat ? CandidatePredictionCalculator::REFINED_REPEAT_VERSION : CandidatePredictionCalculator::MODEL_VERSION,
            ($repeat ? TimePredictionMethod::Personal : TimePredictionMethod::Statistical)->value,
        );
    }

    /**
     * Whether the player ($player, SQL) took part in the result - the one who added it or one of its puzzlers
     * (custom_pst_team_puzzlers_gin): any kind, timed or not, so that a break is a break from everything.
     */
    public static function tookPart(string $timeAlias, string $player): string
    {
        return "({$timeAlias}.player_id = {$player} OR ({$timeAlias}.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST({$player} AS UUID))))";
    }
}
