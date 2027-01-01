<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\PuzzleChess;

enum PuzzleChessState: string
{
    case Ready = 'ready';
    case Running = 'running';
    case Paused = 'paused';
    case Out = 'out';
    case Finished = 'finished';
    case Dropped = 'dropped';
}
