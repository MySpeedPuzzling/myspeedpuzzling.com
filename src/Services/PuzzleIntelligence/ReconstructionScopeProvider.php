<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use SpeedPuzzling\Web\Value\ShownPredictionModel;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The ReconstructionScope of now: the fits (two scalar reads) and the switches PREDICTION_CANDIDATE_ROWS /
 * PREDICTION_SHOWN_MODEL.
 */
readonly final class ReconstructionScopeProvider
{
    public function __construct(
        private PredictionModelParametersProvider $parametersProvider,
        // PREDICTION_CANDIDATE_ROWS: the candidate model's rows (v4, never shown) only while on, or asked for
        #[Autowire(param: 'predictionCandidateRows')]
        private bool $candidateRows = false,
        // PREDICTION_SHOWN_MODEL: v7 / v8 / v9 = the shown prediction is the candidate's (its rows are then always written)
        #[Autowire(param: 'predictionShownModel')]
        private string $shownModel = 'v3',
    ) {
    }

    /**
     * @param bool $candidateRequested the candidate's rows asked for while PREDICTION_CANDIDATE_ROWS is off (`--candidate`)
     */
    public function current(bool $candidateRequested = false): ReconstructionScope
    {
        $fittedAt = $this->parametersProvider->fittedAt();
        $shown = ShownPredictionModel::fromSetting($this->shownModel);
        $candidateShown = $shown->isCandidate();
        // The candidate model: its predictions once it is fitted, with the statistical model's - always while it is shown
        // ... and whether its fit carries the v8 repeat model (RepeatSkillModel) - the same statement
        $candidateFit = $fittedAt !== null && ($this->candidateRows || $candidateRequested || $candidateShown)
            ? $this->parametersProvider->candidateFit()
            : null;
        $candidateFittedAt = $candidateFit[0] ?? null;
        $skillRepeats = $candidateFit[1] ?? false;
        // v9 builds on v8: its correction counts only with v8's repeat model
        $correctedRepeats = $skillRepeats && ($candidateFit[2] ?? false);
        // ... and so does v10's
        $playerCorrectedRepeats = $skillRepeats && ($candidateFit[3] ?? false);
        // v11 moves v10's repeat: only with v10's correction
        $refinedRepeats = $playerCorrectedRepeats && ($candidateFit[4] ?? false);
        // v12 is built on v7's first tries and v11's repeats
        $ownRecordFittedAt = $refinedRepeats ? $candidateFit[5] ?? null : null;
        // v13 moves v12's repeats
        $usualChangeFittedAt = $ownRecordFittedAt !== null ? $candidateFit[6] ?? null : null;

        return new ReconstructionScope(
            $fittedAt,
            $candidateFittedAt,
            // The candidate's while it is the shown model and fitted (v8: with its repeat model, v9: with its correction too),
            // else the statistical model's
            $shown->effective($candidateFittedAt !== null, $skillRepeats, $correctedRepeats, $playerCorrectedRepeats, $refinedRepeats, $ownRecordFittedAt !== null, $usualChangeFittedAt !== null),
            $skillRepeats,
            $correctedRepeats,
            $playerCorrectedRepeats,
            $refinedRepeats,
            $ownRecordFittedAt,
            $usualChangeFittedAt,
        );
    }
}
