<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Value\RegistrationAnswerRefusal;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\RegistrationQuestionRefusal;
use SpeedPuzzling\Web\Value\RegistrationQuestions;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A registration without an answer the organiser asks for (RegistrationQuestions) - thrown before anything changed.
 */
final class RegistrationAnswersMissing extends ConflictHttpException
{
    /**
     * @param list<RegistrationAnswerRefusal> $refusals
     * @param array<string, RegistrationQuestionRefusal> $ownRefusals of the organiser's own questions, by the question's id
     */
    public function __construct(
        public readonly array $refusals,
        public readonly array $ownRefusals = [],
    ) {
        parent::__construct('Registration answers missing: ' . implode(', ', [
            ...array_map(static fn (RegistrationAnswerRefusal $refusal): string => $refusal->value, $refusals),
            ...array_map(static fn (RegistrationQuestionRefusal $refusal): string => 'own question ' . $refusal->value, array_values($ownRefusals)),
        ]));
    }

    /**
     * @param array<string, RegistrationQuestionRefusal> $ownRefusals said together with the rest (RegistrationOwnQuestions::read())
     *
     * @throws self
     */
    public static function check(RegistrationQuestions $questions, RegistrationAnswers $answers, array $ownRefusals = []): void
    {
        $refusals = $questions->missingIn($answers);

        if ($refusals !== [] || $ownRefusals !== []) {
            throw new self($refusals, $ownRefusals);
        }
    }
}
