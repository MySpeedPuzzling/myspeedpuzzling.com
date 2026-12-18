<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\RankingPersonNotFound;
use SpeedPuzzling\Web\Message\NameRankingPerson;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingAnswers;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class NameRankingPersonHandler
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private RankingAnswers $answers,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws RankingPersonNotFound
     */
    public function __invoke(NameRankingPerson $message): void
    {
        $league = $this->repository->ranking($message->leagueId);
        $this->answers->name($league, $this->repository->person($league, $message->personId), $message->shownName);
    }
}
