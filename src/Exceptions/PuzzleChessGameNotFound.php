<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Also for a game that is there and not theirs
 */
final class PuzzleChessGameNotFound extends NotFoundHttpException
{
}
