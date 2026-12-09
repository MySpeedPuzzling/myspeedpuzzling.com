<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * The shared "When?" of "Mark as solved" is no date a backlog can have: `reason` is `invalid` (not a day, month or
 * year; a day without its month) or `future` - also the translation key `mark_solved.when.error.<reason>`.
 */
final class InvalidSolveDate extends \Exception
{
    public function __construct(
        public readonly string $reason,
    ) {
        parent::__construct(sprintf('Invalid solve date: %s', $reason));
    }
}
