<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A moderator decided it first, it was taken back, or the box has all of it already.
 */
final class PuzzleBoxChangeRequestAlreadyDecided extends ConflictHttpException
{
}
