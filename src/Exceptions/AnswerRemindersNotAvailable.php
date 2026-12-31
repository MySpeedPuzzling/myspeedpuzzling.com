<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Nobody can be asked for missing answers now (AnswerReminders::areOpenAt()). Nothing was changed.
 */
final class AnswerRemindersNotAvailable extends ConflictHttpException
{
}
