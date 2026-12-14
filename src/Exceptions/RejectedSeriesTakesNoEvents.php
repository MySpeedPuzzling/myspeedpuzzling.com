<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A series an admin rejected is never public - an event moved into it would disappear (MoveEventToSeries). No page offers one.
 */
final class RejectedSeriesTakesNoEvents extends ConflictHttpException
{
    public function __construct()
    {
        parent::__construct('The target series was rejected - no event can move into it. Nothing was changed.');
    }
}
