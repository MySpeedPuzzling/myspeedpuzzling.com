<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Showing the participants' cameras on more pages while people puzzle refused: each participant is asked before the start,
 * so from then until a Reset the setting only goes down (OnlineRound::mayChangeCallsWhilePuzzlingTo()). Thrown before anything was written.
 * An HTTP exception, so UnwrapHttpExceptionMiddleware hands it to the controller as itself.
 */
final class OnlineCallsWhilePuzzlingLocked extends ConflictHttpException
{
    // What the round's Online timing settings say when a page opened before the start tries it
    /** In the domain `validators`: the form says it too */
    public const string TRANSLATION_KEY = 'online_round_calls_locked';

    public function __construct()
    {
        parent::__construct('From the round\'s start until a Reset the cameras of others while puzzling can only be shown on fewer pages. Nothing was changed.');
    }
}
