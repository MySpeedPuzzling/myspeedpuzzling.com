<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PredictionZone;
use SpeedPuzzling\Web\Value\PuzzlingBreak;
use SpeedPuzzling\Web\Value\RecapTextSet;
use SpeedPuzzling\Web\Value\SolveBreak;

/**
 * Everything the recap's prediction card shows (templates/added_time_recap/_prediction_card.html.twig), built by
 * RecapPredictionCardBuilder - the template only prints and translates (docs/features/insights/prediction-feel.md).
 */
final readonly class RecapPredictionCard
{
    /**
     * @param array<string, int|string> $basisParams
     * @param list<RecapPredictionFact> $facts
     */
    public function __construct(
        public PredictionZone $zone,
        // Solved days before it was added: we say what we would have predicted then, without any verdict
        public bool $backDated,
        // Which set the headline and the message were drawn from; null = nobody is addressed (another member looks)
        public null|RecapTextSet $textSet,
        public null|string $headlineKey,
        public null|string $messageKey,
        public bool $firstTry,
        public null|int $attempt,
        public string $timeText,
        public string $rangeText,
        // The end of the whole range, for a time past the likely window but inside it; null otherwise
        public null|string $slowerLimitText,
        public PredictionZoneBar $bar,
        public null|RecapGoodNews $goodNews,
        public string $basisKey,
        public array $basisParams,
        // A long break since the player's last solve of the puzzle - the prediction counted it in, and the card says so
        public null|SolveBreak $break,
        // A long break from puzzling altogether - the prediction counted it in. The template says this one when both apply: it
        // holds the other one, and it is what makes us less sure (the last solve's date is among the facts anyway)
        public null|PuzzlingBreak $away,
        // The prediction also knew what kinds of puzzles suit the player
        public bool $tuned,
        public array $facts,
        public null|TimePredictionResult $nextTry,
        public null|string $nextTryRangeText,
        public null|string $nextTryText,
        // The player's best time here, where the next try is expected no faster than it: the range leads then, with a word
        // about the best time instead of a number that reads as "you will be slower" (OwnBestOutlook)
        public null|string $nextTryBestText,
        // The whole card (message, good news, basis line, "Why?" facts, next try) - for the player themselves and for an
        // admin. Anybody else sees the time, our prediction and the bar only: the rest is the player's own history
        public bool $full = true,
    ) {
    }
}
