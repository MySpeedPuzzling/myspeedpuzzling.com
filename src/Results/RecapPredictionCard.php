<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PredictionWindow;
use SpeedPuzzling\Web\Value\RecapPredictionOutcome;

/**
 * Everything the recap's prediction card shows (templates/added_time_recap/_prediction_card.html.twig), built by
 * RecapPredictionCardBuilder - the template only prints and translates. Positions on the window bar are percentages of
 * the bar's width (docs/features/insights/README.md §3 "Prediction windows").
 */
final readonly class RecapPredictionCard
{
    /**
     * @param array<string, int|string> $basisParams
     * @param list<RecapPredictionFact> $facts
     */
    public function __construct(
        public RecapPredictionOutcome $outcome,
        public bool $firstTry,
        public null|int $attempt,
        // How far the time lies outside the shown window (0 inside), as text ("3 min", "43s")
        public string $marginText,
        // A miss by more than the window is wide - a calmer headline than "Just past"
        public bool $farPast,
        public string $timeText,
        public PredictionWindow $window,
        public string $rangeText,
        public string $lowLabel,
        public string $highLabel,
        public bool $calibrated,
        public float $band50Left,
        public float $band50Width,
        public null|float $band80Left,
        public null|float $band80Width,
        public float $dot,
        public string $basisKey,
        public array $basisParams,
        public bool $tuned,
        public array $facts,
        public null|TimePredictionResult $nextTry,
        public null|string $nextTryRangeText,
        public null|string $nextTryText,
        // The whole card (basis line, "Why?" facts, next try) - for the player themselves and for an admin. Anybody
        // else sees the window, the bar and a neutral headline only: the facts are the player's own history
        public bool $full = true,
    ) {
    }
}
