<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How a solve sits against its shown prediction window on the recap (docs/features/insights/README.md §3 "Prediction
 * windows"): inside it, ahead of it (faster), past it (slower) - or, for a solve added days after it was solved, no
 * verdict at all (BackThen): the window is shown as what we would have predicted.
 */
enum RecapPredictionOutcome: string
{
    case Inside = 'inside';
    case Ahead = 'ahead';
    case Past = 'past';
    case BackThen = 'back_then';
}
