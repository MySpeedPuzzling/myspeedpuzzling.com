<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A comment on a result that does not exist, or that the player may not see or act on (docs/features/home-
 * feed/phase-4-comments.md) - answered like a result one cannot see.
 */
final class ResultCommentNotFound extends NotFoundHttpException
{
}
