<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Hide from my profile" is offered only on a pair/team result another player added, to its registered members
 * (docs/features/result-photos.md) - the tracker decides with "Show to others", anybody else has nothing to hide
 */
final class NotATeammatesResult extends NotFoundHttpException
{
}
