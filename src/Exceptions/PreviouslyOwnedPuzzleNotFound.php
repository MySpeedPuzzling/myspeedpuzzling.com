<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A "Previously owned" entry that does not exist - or is somebody else's: the two are never told apart.
 */
final class PreviouslyOwnedPuzzleNotFound extends NotFoundHttpException
{
}
