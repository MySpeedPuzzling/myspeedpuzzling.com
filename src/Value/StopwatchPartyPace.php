<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where somebody is who puzzles at their own pace beside the others. It goes by their clock: whether they saved a result is not said
 */
enum StopwatchPartyPace: string
{
    case Waiting = 'waiting';
    case Puzzling = 'puzzling';
    case Done = 'done';
    // Never stopped. Their clock still runs and a later Stop brings the time
    case NoTime = 'no_time';
}
