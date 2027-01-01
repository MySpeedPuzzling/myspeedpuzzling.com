<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * Another game has this id, or somebody else kept it. Which of the two is never said
 */
final class PuzzleChessGameIdTaken extends \Exception
{
}
