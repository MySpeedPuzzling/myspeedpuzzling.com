<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why an event's rounds keep their days when its date changes (EventDateShift) - its organiser moves them on the Rounds page
 */
enum RoundsStayReason: string
{
    case Results = 'results';
    case Stopwatch = 'stopwatch';
    case SecretPuzzle = 'secret_puzzle';
}
