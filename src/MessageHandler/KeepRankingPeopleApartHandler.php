<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\RankingPersonNotFound;
use SpeedPuzzling\Web\Message\KeepRankingPeopleApart;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingAnswers;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class KeepRankingPeopleApartHandler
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
    public function __invoke(KeepRankingPeopleApart $message): void
    {
        $league = $this->repository->ranking($message->leagueId);
        $this->answers->apart($league, $this->repository->person($league, $message->personId), $this->repository->person($league, $message->otherPersonId));
    }
}
