<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\RankingPeopleNotOne;
use SpeedPuzzling\Web\Exceptions\RankingPersonNotFound;
use SpeedPuzzling\Web\Message\MergeRankingPeople;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingAnswers;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class MergeRankingPeopleHandler
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private RankingAnswers $answers,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws RankingPersonNotFound
     * @throws RankingPeopleNotOne
     */
    public function __invoke(MergeRankingPeople $message): void
    {
        $league = $this->repository->ranking($message->leagueId);
        $this->answers->merge($league, $this->repository->person($league, $message->keptPersonId), $this->repository->person($league, $message->mergedPersonId));
    }
}
