<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A change of a round's camera mode (camera on the puzzle / simple timer, docs/features/online-competitions/join-link.md
 * §3.1) refused: like finish detection it is fixed from the round's start until a Reset (OnlineRound::
 * cameraModeLockedAt()) - the phones decided at the start whether they film. Thrown before anything was written. An
 * HTTP exception, so UnwrapHttpExceptionMiddleware hands it to the controller as itself.
 */
final class OnlineCameraModeLocked extends ConflictHttpException
{
    public const string TRANSLATION_KEY = 'online_rounds.settings.camera_mode.locked_refused';

    public function __construct()
    {
        parent::__construct('The camera mode is fixed from the round\'s start until a Reset. Nothing was changed.');
    }
}
