<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\WithHttpStatus;

/**
 * More puzzles ticked than one request changes (Value\PuzzleSelection) - refused before anything is read or written; the
 * player gets the reason in the window (TooManyPuzzlesSelectedSubscriber).
 */
#[WithHttpStatus(Response::HTTP_UNPROCESSABLE_ENTITY)]
final class TooManyPuzzlesSelected extends \Exception
{
    public function __construct(
        public readonly int $max,
    ) {
        parent::__construct(sprintf('More puzzles selected than one request changes (at most %d)', $max));
    }
}
