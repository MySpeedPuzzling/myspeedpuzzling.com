<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Sent without a change, or the box has all of it already.
 */
final class PuzzleBoxChangeSaysNothingNew extends UnprocessableEntityHttpException
{
}
