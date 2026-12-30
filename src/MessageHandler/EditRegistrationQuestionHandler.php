<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\InvalidRegistrationQuestion;
use SpeedPuzzling\Web\Exceptions\RegistrationQuestionNotFound;
use SpeedPuzzling\Web\Message\EditRegistrationQuestion;
use SpeedPuzzling\Web\Query\GetRegistrationQuestions;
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
        private GetRegistrationQuestions $getRegistrationQuestions,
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
        $people = $question->kind->hasOptions() ? $this->getRegistrationQuestions->peopleByChosenOption($question->id->toString()) : [];
        // Also what only somebody chose who cancelled: they may come back with it
        $chosen = array_map(strval(...), array_keys($people));
        $problems = $message->draft->problems($question->kind, $question->preset, $this->rounds->forPairsAndTeams($rounds));

        if ($question->countOptionsAfter($message->draft, $chosen) > RegistrationQuestion::MAX_OPTIONS_KEPT && in_array(RegistrationQuestionProblem::TooManyOptions, $problems, true) === false) {
            $problems[] = RegistrationQuestionProblem::TooManyOptions;
        }

        if ($message->draft->renamesWhatPeopleChose($question->question()->options, $people)) {
            $problems[] = RegistrationQuestionProblem::ChosenOptionRenamed;
        }

        InvalidRegistrationQuestion::check($problems);
        $question->change($message->draft, $this->rounds->chosen($rounds, $message->draft), $chosen);
    }
}
