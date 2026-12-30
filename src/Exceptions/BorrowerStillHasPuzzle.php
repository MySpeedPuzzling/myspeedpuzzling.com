<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The name stays while an organization has a puzzle lent to it
 */
final class BorrowerStillHasPuzzle extends ConflictHttpException
{
}
