<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

enum StopwatchTapAction: string
{
    case Start = 'start';
    case Stop = 'stop';
    case Continue = 'continue';
}
