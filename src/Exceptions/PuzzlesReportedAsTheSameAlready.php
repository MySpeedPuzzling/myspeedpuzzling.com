<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A duplicate report of exactly these puzzles waits for a moderator - a second one would only be decided twice.
 * An HTTP exception, so UnwrapHttpExceptionMiddleware hands it to the controller as itself.
 */
final class PuzzlesReportedAsTheSameAlready extends ConflictHttpException
{
    public function __construct(
        readonly public string $waitingMergeRequestId,
    ) {
        parent::__construct('These puzzles are reported as the same one already');
    }
}
