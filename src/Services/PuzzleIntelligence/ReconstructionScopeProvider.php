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
        // PREDICTION_SHOWN_MODEL: v7 = the shown prediction is the candidate's (its rows are then always written)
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
        $candidateShown = ShownPredictionModel::fromSetting($this->shownModel)->isCandidate();
        // The candidate model: its predictions once it is fitted, with the statistical model's - always while it is shown
        $candidateFittedAt = $fittedAt !== null && ($this->candidateRows || $candidateRequested || $candidateShown)
            ? $this->parametersProvider->candidateFittedAt()
            : null;

        return new ReconstructionScope(
            $fittedAt,
            $candidateFittedAt,
            // The candidate's while it is the shown model and fitted, else the statistical model's
            ShownPredictionModel::effective($candidateShown && $candidateFittedAt !== null),
        );
    }
}
