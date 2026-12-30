<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Value\RegistrationQuestionProblem;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A question of the organiser's own that cannot be saved as sent - thrown before anything changed.
 */
final class InvalidRegistrationQuestion extends UnprocessableEntityHttpException
{
    /**
     * @param non-empty-list<RegistrationQuestionProblem> $problems
     */
    public function __construct(
        public readonly array $problems,
    ) {
        parent::__construct('Registration question refused: ' . implode(', ', array_map(static fn (RegistrationQuestionProblem $problem): string => $problem->value, $problems)));
    }

    /**
     * @param list<RegistrationQuestionProblem> $problems
     *
     * @throws self
     */
    public static function check(array $problems): void
    {
        if ($problems !== []) {
            throw new self($problems);
        }
    }
}
