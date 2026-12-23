<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Somebody answered the card first, or nothing is left to decide.
 */
final class PuzzleBoxSuggestionAlreadyDecided extends ConflictHttpException
{
}
