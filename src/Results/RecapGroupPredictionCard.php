<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RoughEstimateNote;

/**
 * The recap's card for a pair/team result (D6, docs/features/pair-team-predictions/README.md): what was predicted for it
 * (its frozen `group_shown` row) and the line-up's next try together, built by RecapGroupPredictionCardBuilder - the
 * template (templates/added_time_recap/_group_prediction_card.html.twig) only prints and translates.
 *
 * A rough prediction (D5 + the gate verdict) has no "likely" window: no bar, the estimate as "≈ time" and the verdict
 * against it; `predicted` null = nothing was predicted for this result (back-dated, no fit yet), the next try alone.
 */
final readonly class RecapGroupPredictionCard
{
    /**
     * @param array<string, int|string> $basisParams
     */
    public function __construct(
        public bool $pair,
        public null|RecapGroupPredicted $predicted,
        public string $basisKey,
        public array $basisParams,
        public null|LineUpEstimate $nextTry,
        public null|string $nextTryText,
        // Null for a rough next try - no "likely" range (D5, the gate verdict)
        public null|string $nextTryRangeText,
        // The whole card (basis line, next try) - a member of the line-up, or an admin; anybody else: the prediction and a
        // neutral headline only
        public bool $full,
        // Why a rough prediction was rough (RoughEstimateNote): a guest of the stored line-up by name, else the generic
        // sentence - for a member of the line-up ("… you add together") or neutral for anybody else; null when not rough
        public null|RoughEstimateNote $roughNote = null,
    ) {
    }
}
