<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A request to borrow or buy was to be withdrawn from a page that still showed it as waiting: the other side has said yes
 * since, so the player looks again and is asked (docs/features/undo.md "Requests, pairs and listings").
 */
final class RequestAnsweredMeanwhile extends ConflictHttpException
{
}
