<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use RuntimeException;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Value\CandidateModelParameters;
use SpeedPuzzling\Web\Value\RepeatCorrectionInputs;
use SpeedPuzzling\Web\Value\RepeatRefinementInputs;

/**
 * The candidate's calculator with v10's or v11's repeat throwing; everything else is the real one.
 */
final readonly class FailingRepeatCalculator extends CandidatePredictionCalculator
{
    public function __construct(private int $failingVersion)
    {
    }

    public function playerCorrectedRepeat(TimePredictionResult $skillRepeat, RepeatCorrectionInputs $inputs, CandidateModelParameters $parameters): null|TimePredictionResult
    {
        return $this->failingVersion === self::PLAYER_CORRECTED_REPEAT_VERSION ? throw new RuntimeException('v10 fails') : parent::playerCorrectedRepeat($skillRepeat, $inputs, $parameters);
    }

    public function refinedRepeat(TimePredictionResult $v10, RepeatRefinementInputs $inputs, CandidateModelParameters $parameters): null|TimePredictionResult
    {
        return $this->failingVersion === self::REFINED_REPEAT_VERSION ? throw new RuntimeException('v11 fails') : parent::refinedRepeat($v10, $inputs, $parameters);
    }
}
