<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * An edit of a comment by somebody else than its author, or after the 15-minute window (docs/features/home-
 * feed/phase-4-comments.md "Edits and deletes") - answered 404.
 */
final class ResultCommentNotEditable extends NotFoundHttpException
{
}
