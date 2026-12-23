<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A change of a round's extra time (docs/features/online-competitions/extra-time.md) refused: like the camera mode it is
 * fixed from the round's start until a Reset (OnlineRound::extraTimeLockedAt()) - the phones knew at the start whether
 * time's up ends the round. Thrown before anything was written. An HTTP exception, so UnwrapHttpExceptionMiddleware
 * hands it to the controller as itself.
 */
final class OnlineExtraTimeLocked extends ConflictHttpException
{
    public function __construct()
    {
        parent::__construct('The extra time is fixed from the round\'s start until a Reset. Nothing was changed.');
    }
}
