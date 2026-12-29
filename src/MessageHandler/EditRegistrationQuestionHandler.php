<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\InvalidRegistrationQuestion;
use SpeedPuzzling\Web\Exceptions\RegistrationQuestionNotFound;
use SpeedPuzzling\Web\Message\EditRegistrationQuestion;
use SpeedPuzzling\Web\Repository\CompetitionRegistrationQuestionRepository;
use SpeedPuzzling\Web\Services\RegistrationQuestionRounds;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionProblem;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class EditRegistrationQuestionHandler
{
    public function __construct(
        private CompetitionRegistrationQuestionRepository $questionRepository,
        private RegistrationQuestionRounds $rounds,
    ) {
    }

    /**
     * @throws InvalidRegistrationQuestion
     * @throws RegistrationQuestionNotFound
     */
    public function __invoke(EditRegistrationQuestion $message): void
    {
        $question = $this->questionRepository->get($message->competitionId, $message->questionId);
        $rounds = $this->rounds->ofCompetition($question->competition);
        InvalidRegistrationQuestion::check($message->draft->problems($question->kind, $question->preset, $this->rounds->forPairsAndTeams($rounds)));

        $chosen = $question->kind->hasOptions() ? $this->questionRepository->chosenOptionIds($question) : [];

        if ($question->countOptionsAfter($message->draft, $chosen) > RegistrationQuestion::MAX_OPTIONS_KEPT) {
            throw new InvalidRegistrationQuestion([RegistrationQuestionProblem::TooManyOptions]);
        }

        $question->change($message->draft, $this->rounds->chosen($rounds, $message->draft), $chosen);
    }
}
