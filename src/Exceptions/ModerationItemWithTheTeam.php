<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A moderator passed the item to the team ("Not sure", docs/features/moderation-escalation.md) - only an admin
 * decides it now. An HTTP exception, so it reaches the controller as itself (UnwrapHttpExceptionMiddleware).
 */
final class ModerationItemWithTheTeam extends ConflictHttpException
{
    public function __construct()
    {
        parent::__construct('A moderator passed this to the team - only an admin decides it now.');
    }
}
