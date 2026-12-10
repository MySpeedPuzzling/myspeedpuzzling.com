<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;

/**
 * Reconstructs the prediction of every pending solo time of one player and the side-by-side row of the
 * current model (solving_time_prediction) of every solo time that has none, plus the listed times even
 * when they already carry one (an edit invalidated it, and a backfill that was already running may
 * have written a prediction for the time's old data in the meantime). Handled synchronously by the
 * backfill command (one message per player) and asynchronously after a back-dated add or an edit
 * (SolvingTimePredictor).
 *
 * Deliberately no RequiresFreshEntityManagerState: the add/edit handlers dispatch it, and that
 * middleware would clear the entity manager in the middle of their web request. The command clears
 * after every player itself, the messenger worker after every message.
 */
readonly final class BackfillSolvingTimePredictions
{
    public function __construct(
        public string $playerId,
        /** @var list<string> */
        public array $reevaluateTimeIds = [],
        // Also replace the current models' reconstructed side-by-side rows with ones of the current fit - never the shown
        // prediction (frozen once written) nor a live row; only once the model is fitted
        public bool $recomputeReconstructed = false,
        // Also replace every reconstructed image / blend row older than the out-of-fold estimate its puzzle has now (a
        // newer derive) - the one-off before an evaluation of the estimates; only once the model is fitted
        public bool $recomputeImage = false,
        // Also the candidate model's (v4) rows while PREDICTION_CANDIDATE_ROWS is off - the first manual backfill
        // (`--candidate`); with the flag on they come anyway
        public bool $candidateRows = false,
        // When the edit naming $reevaluateTimeIds forgot their predictions: a named time that carries a prediction computed
        // at or before it (a reconstruction that read the old data and wrote after the edit) is replaced, one computed
        // after it (the cron, another message) is kept - frozen. Null (a message queued before 2026-12-10) = only pending
        public null|DateTimeImmutable $invalidatedAt = null,
    ) {
    }
}
