<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use LogicException;
use SpeedPuzzling\Web\Value\RegistrationAnswerRefusal;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\RegistrationQuestionRefusal;
use SpeedPuzzling\Web\Value\RegistrationQuestions;
use SpeedPuzzling\Web\Value\WholeTeamRefusal;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A registration without an answer the organiser asks for (RegistrationQuestions) - thrown before anything changed.
 */
final class RegistrationAnswersMissing extends ConflictHttpException
{
    /**
     * @param list<RegistrationAnswerRefusal> $refusals
     * @param array<string, RegistrationQuestionRefusal> $ownRefusals of the organiser's own questions, by the question's id
     * @param array<string, WholeTeamRefusal> $teamRefusals of the pairs and teams they wrote down, by the round's id
     */
    public function __construct(
        public readonly array $refusals,
        public readonly array $ownRefusals = [],
        public readonly array $teamRefusals = [],
    ) {
        parent::__construct('Registration answers missing: ' . implode(', ', [
            ...array_map(static fn (RegistrationAnswerRefusal $refusal): string => $refusal->value, $refusals),
            ...array_map(static fn (RegistrationQuestionRefusal $refusal): string => 'own question ' . $refusal->value, array_values($ownRefusals)),
            ...array_map(static fn (WholeTeamRefusal $refusal): string => 'team ' . $refusal->value, array_values($teamRefusals)),
        ]));
    }

    /**
     * Everything that is wrong, for the page - never only $refusals: with nothing but an own question open that list is empty
     *
     * @return non-empty-array<string, string> field => translation key
     */
    public function messages(): array
    {
        return self::messagesOf($this->refusals, $this->ownRefusals, $this->teamRefusals) ?: throw new LogicException('Refused without a reason');
    }

    /**
     * @param list<RegistrationAnswerRefusal> $refusals
     * @param array<string, RegistrationQuestionRefusal> $ownRefusals
     * @param array<string, WholeTeamRefusal> $teamRefusals
     *
     * @return array<string, string> field => translation key
     */
    public static function messagesOf(array $refusals, array $ownRefusals, array $teamRefusals = []): array
    {
        $messages = RegistrationAnswerRefusal::messages($refusals);

        foreach ($ownRefusals as $questionId => $refusal) {
            $messages[RegistrationQuestionRefusal::fieldOf($questionId)] = $refusal->message();
        }

        foreach ($teamRefusals as $roundId => $refusal) {
            $messages[WholeTeamRefusal::fieldOf($roundId)] = $refusal->message();
        }

        return $messages;
    }

    /**
     * @param array<string, RegistrationQuestionRefusal> $ownRefusals said together with the rest (RegistrationOwnQuestions::read())
     * @param array<string, WholeTeamRefusal> $teamRefusals the same (WholeTeams::readAll())
     *
     * @throws self
     */
    public static function check(RegistrationQuestions $questions, RegistrationAnswers $answers, array $ownRefusals = [], array $teamRefusals = []): void
    {
        $refusals = $questions->missingIn($answers);

        if ($refusals !== [] || $ownRefusals !== [] || $teamRefusals !== []) {
            throw new self($refusals, $ownRefusals, $teamRefusals);
        }
    }
}
