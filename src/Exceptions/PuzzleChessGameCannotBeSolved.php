<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * "Add the puzzle to our solved ones" without a puzzle, with one that is a secret again, or with nobody left who has a name
 */
final class PuzzleChessGameCannotBeSolved extends \Exception
{
}
