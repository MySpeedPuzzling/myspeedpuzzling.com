<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationQuestion;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidRegistrationQuestion;
use SpeedPuzzling\Web\Message\AddPairOrTeamQuestions;
use SpeedPuzzling\Web\Repository\CompetitionRegistrationQuestionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Services\RegistrationQuestionRounds;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RegistrationQuestionProblem;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AddPairOrTeamQuestionsHandler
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
    public function __invoke(AddPairOrTeamQuestions $message): void
    {
        $competition = $this->competitionRepository->get($message->competitionId);
        $questions = $this->questionRepository->ofCompetition($message->competitionId);
        $rounds = $this->rounds->ofCompetition($competition);
        $drafts = array_map(static fn (string $roundId): RegistrationQuestionDraft => new RegistrationQuestionDraft(
            asksTeamName: $message->asksTeamName,
            asksPeople: $message->asksPeople,
            roundIds: [$roundId],
        ), array_values(array_unique(array_map(strtolower(...), $message->roundIds))));
        $problems = [];

        // None at all: the draft of no round says so
        foreach ($drafts !== [] ? $drafts : [new RegistrationQuestionDraft(asksTeamName: $message->asksTeamName, asksPeople: $message->asksPeople)] as $draft) {
            foreach ($draft->problems(RegistrationQuestionKind::PairOrTeam, null, $this->rounds->forPairsAndTeams($rounds)) as $problem) {
                $problems[$problem->value] = $problem;
            }
        }

        foreach ($questions as $question) {
            if ($question->kind === RegistrationQuestionKind::PairOrTeam && array_any($drafts, static fn (RegistrationQuestionDraft $draft): bool => array_intersect($draft->roundIds, $question->question()->roundIds) !== [])) {
                $problems[RegistrationQuestionProblem::RoundAskedAlready->value] = RegistrationQuestionProblem::RoundAskedAlready;
            }
        }

        $asked = array_filter($questions, static fn (CompetitionRegistrationQuestion $question): bool => $question->isAside() === false);

        if (count($asked) + count($drafts) > RegistrationQuestion::MAX_IN_USE) {
            $problems[] = RegistrationQuestionProblem::TooManyQuestions;
        } elseif (count($questions) + count($drafts) > RegistrationQuestion::MAX_KEPT) {
            $problems[] = RegistrationQuestionProblem::TooManyKept;
        }

        InvalidRegistrationQuestion::check(array_values($problems));

        $position = CompetitionRegistrationQuestion::positionAfter($questions);

        foreach ($drafts as $draft) {
            $question = new CompetitionRegistrationQuestion(Uuid::uuid7(), $competition, RegistrationQuestionKind::PairOrTeam, null, $position++, $this->clock->now());
            $question->change($draft, $this->rounds->chosen($rounds, $draft));
            $this->questionRepository->save($question);
        }

        $competition->changeHasOwnRegistrationQuestions(true);
    }
}
