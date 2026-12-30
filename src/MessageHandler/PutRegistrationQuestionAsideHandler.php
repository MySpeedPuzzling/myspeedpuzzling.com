<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationQuestion;
use SpeedPuzzling\Web\Exceptions\InvalidRegistrationQuestion;
use SpeedPuzzling\Web\Exceptions\RegistrationQuestionNotFound;
use SpeedPuzzling\Web\Message\PutRegistrationQuestionAside;
use SpeedPuzzling\Web\Repository\CompetitionRegistrationQuestionRepository;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionProblem;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class PutRegistrationQuestionAsideHandler
{
    public function __construct(
        private CompetitionRegistrationQuestionRepository $questionRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws InvalidRegistrationQuestion
     * @throws RegistrationQuestionNotFound
     */
    public function __invoke(PutRegistrationQuestionAside $message): void
    {
        $question = $this->questionRepository->get($message->competitionId, $message->questionId);

        if ($question->isAside() === $message->aside) {
            return;
        }

        if ($message->aside) {
            $question->putAside($this->clock->now());

            return;
        }

        $questions = $this->questionRepository->ofCompetition($message->competitionId);
        $asked = array_filter($questions, static fn (CompetitionRegistrationQuestion $other): bool => $other->isAside() === false);
        InvalidRegistrationQuestion::check(count($asked) >= RegistrationQuestion::MAX_IN_USE ? [RegistrationQuestionProblem::TooManyQuestions] : []);
        $question->bringBack(CompetitionRegistrationQuestion::positionAfter($questions));
    }
}
