<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * An event an admin rejected does not move into a series (MoveEventToSeries): an edition's approval is its series', so
 * the move would make it public.
 */
final class RejectedEventNotMovable extends ConflictHttpException
{
    public function __construct()
    {
        parent::__construct('The event was rejected - it cannot become a date of a series. Nothing was changed.');
    }
}
