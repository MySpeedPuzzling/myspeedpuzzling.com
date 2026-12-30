<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationQuestion;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidRegistrationQuestion;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Repository\CompetitionRegistrationQuestionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Services\RegistrationQuestionRounds;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionProblem;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AddRegistrationQuestionHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private CompetitionRegistrationQuestionRepository $questionRepository,
        private RegistrationQuestionRounds $rounds,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws InvalidRegistrationQuestion
     */
    public function __invoke(AddRegistrationQuestion $message): void
    {
        $competition = $this->competitionRepository->get($message->competitionId);
        $questions = $this->questionRepository->ofCompetition($message->competitionId);
        $asked = array_filter($questions, static fn (CompetitionRegistrationQuestion $question): bool => $question->isAside() === false);
        $rounds = $this->rounds->ofCompetition($competition);
        $tooMany = match (true) {
            count($asked) >= RegistrationQuestion::MAX_IN_USE => [RegistrationQuestionProblem::TooManyQuestions],
            count($questions) >= RegistrationQuestion::MAX_KEPT => [RegistrationQuestionProblem::TooManyKept],
            default => [],
        };

        InvalidRegistrationQuestion::check([
            ...$message->draft->problems($message->kind, $message->preset, $this->rounds->forPairsAndTeams($rounds)),
            ...$tooMany,
        ]);

        $question = new CompetitionRegistrationQuestion(
            $message->questionId,
            $competition,
            $message->kind,
            $message->preset,
            CompetitionRegistrationQuestion::positionAfter($questions),
            $this->clock->now(),
        );
        $question->change($message->draft, $this->rounds->chosen($rounds, $message->draft));
        $this->questionRepository->save($question);
        $competition->changeHasOwnRegistrationQuestions(true);
    }
}
