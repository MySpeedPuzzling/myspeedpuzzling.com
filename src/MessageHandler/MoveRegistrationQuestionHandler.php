<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\CompetitionRegistrationQuestion;
use SpeedPuzzling\Web\Exceptions\RegistrationQuestionNotFound;
use SpeedPuzzling\Web\Message\MoveRegistrationQuestion;
use SpeedPuzzling\Web\Repository\CompetitionRegistrationQuestionRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class MoveRegistrationQuestionHandler
{
    public function __construct(
        private CompetitionRegistrationQuestionRepository $questionRepository,
    ) {
    }

    /**
     * @throws RegistrationQuestionNotFound
     */
    public function __invoke(MoveRegistrationQuestion $message): void
    {
        $asked = array_filter(
            $this->questionRepository->ofCompetition($message->competitionId),
            static fn (CompetitionRegistrationQuestion $question): bool => $question->isAside() === false,
        );
        $order = array_keys($asked);
        $from = array_search(strtolower($message->questionId), $order, true);

        if ($from === false) {
            throw new RegistrationQuestionNotFound();
        }

        $to = $message->up ? $from - 1 : $from + 1;

        if (isset($order[$to]) === false) {
            // Moved to the end of the list in another tab already
            return;
        }

        [$order[$from], $order[$to]] = [$order[$to], $order[$from]];

        foreach ($order as $position => $id) {
            $asked[$id]->moveTo($position);
        }
    }
}
