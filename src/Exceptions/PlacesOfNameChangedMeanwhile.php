<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The name appeared in an event or a ranking whose lock the deletion does not hold, between the look for the places and the
 * deletion - or the places are not those somebody said yes to. Nothing was written - asked again, it is found there.
 *
 * An HTTP exception, so that a controller can catch it: UnwrapHttpExceptionMiddleware takes only those out of Messenger's wrapper.
 */
final class PlacesOfNameChangedMeanwhile extends ConflictHttpException
{
}
