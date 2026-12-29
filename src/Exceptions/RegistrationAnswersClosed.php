<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The last day for changing one's answers is over (Competition::takesChangedRegistrationAnswers()): the organisers can still
 * correct them.
 */
final class RegistrationAnswersClosed extends ConflictHttpException
{
}
