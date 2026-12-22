<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A box (or the answer "separate boxes") that cannot be saved - checked before anything is changed. The message says why
 * in English, for the moderator.
 */
final class InvalidPuzzleBox extends UnprocessableEntityHttpException
{
}
