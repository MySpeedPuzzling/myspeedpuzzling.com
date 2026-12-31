<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How warm the phone is in the hand after a measuring run (CallMeasurementResult): no browser tells it, so it is chosen
 */
enum CallMeasurementWarmth: string
{
    case Cool = 'cool';
    case Warm = 'warm';
    case Hot = 'hot';
}
