<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One first try with a stored picture-only prediction of the shown candidate model (gate v3,
 * docs/features/insights/image-estimate-gates.md "Gate v3"): the `candidate` row of CandidatePredictionCalculator's
 * version predicted at k = 0 from the picture's estimate (difficulty_source = image) - what a member meets as "Estimated
 * from the picture" while PREDICTION_SHOWN_MODEL = v7. The size group, image kind and estimate generation are the
 * candidate row's own (the estimate it rested on); the reference is the statistical model's row of the same time where
 * that one was itself at k = 0 - the brand × pieces prior (null elsewhere: the row counts for the windows' honesty only).
 */
readonly final class CandidatePictureEvaluationRow
{
    public function __construct(
        public PiecesGroup $sizeGroup,
        public ImageKind $imageKind,
        // "<model> <model version>" (ImagePriorInput::generation())
        public string $estimateModel,
        public int $actualSeconds,
        public StoredPredictionWindows $candidate,
        public null|StoredPredictionWindows $reference,
        // When the puzzle was solved (finished_at, else tracked_at - epoch seconds): the out-of-period split
        public float $solvedAt,
        public bool $live,
    ) {
    }
}
