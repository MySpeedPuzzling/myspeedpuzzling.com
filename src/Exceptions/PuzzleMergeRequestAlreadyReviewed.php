<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Only a pending merge request can be decided - somebody else approved or rejected it first, or other merges left it
 * with nothing to merge (outdated). Deciding it again would overwrite their decision.
 */
final class PuzzleMergeRequestAlreadyReviewed extends ConflictHttpException
{
}
