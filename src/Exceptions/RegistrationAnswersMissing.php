<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Value\RegistrationAnswerRefusal;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\RegistrationQuestions;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A registration without an answer the organiser asks for (RegistrationQuestions) - thrown before anything changed.
 */
final class RegistrationAnswersMissing extends ConflictHttpException
{
    /**
     * @param non-empty-list<RegistrationAnswerRefusal> $refusals
     */
    public function __construct(
        public readonly array $refusals,
    ) {
        parent::__construct('Registration answers missing: ' . implode(', ', array_map(static fn (RegistrationAnswerRefusal $refusal): string => $refusal->value, $refusals)));
    }

    /**
     * @throws self
     */
    public static function check(RegistrationQuestions $questions, RegistrationAnswers $answers): void
    {
        $refusals = $questions->missingIn($answers);

        if ($refusals !== []) {
            throw new self($refusals);
        }
    }
}
