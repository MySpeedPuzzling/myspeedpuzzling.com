<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A question, answer or tip that does not exist, or that the player may not see or act on, or a puzzle that takes no
 * questions and tips (docs/features/home-feed/phase-5-puzzle-qa.md "Who may write") - answered like an unknown entry.
 */
final class PuzzleQaNotWritable extends NotFoundHttpException
{
}
