<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\InvalidRegistrationQuestion;
use SpeedPuzzling\Web\Exceptions\RegistrationQuestionNotFound;
use SpeedPuzzling\Web\Message\DeleteRegistrationQuestion;
use SpeedPuzzling\Web\Repository\CompetitionRegistrationQuestionRepository;
use SpeedPuzzling\Web\Value\RegistrationQuestionProblem;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class DeleteRegistrationQuestionHandler
{
    public function __construct(
        private CompetitionRegistrationQuestionRepository $questionRepository,
    ) {
    }

    /**
     * @throws InvalidRegistrationQuestion
     * @throws RegistrationQuestionNotFound
     */
    public function __invoke(DeleteRegistrationQuestion $message): void
    {
        $question = $this->questionRepository->get($message->competitionId, $message->questionId);
        InvalidRegistrationQuestion::check($question->isAside() ? [] : [RegistrationQuestionProblem::StillAsked]);

        $isLast = count($this->questionRepository->ofCompetition($message->competitionId)) === 1;
        $this->questionRepository->delete($question);

        if ($isLast) {
            $question->competition->changeHasOwnRegistrationQuestions(false);
        }
    }
}
