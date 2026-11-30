<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * "Not sure" refused: the item no longer waits for a decision, is with the team already, or the one pressing it is an
 * admin (nobody to pass it to).
 */
final class ModerationItemNotEscalatable extends ConflictHttpException
{
}
