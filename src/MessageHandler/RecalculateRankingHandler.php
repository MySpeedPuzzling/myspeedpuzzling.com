<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\AnnounceRankingChange;
use SpeedPuzzling\Web\Message\RecalculateRanking;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingRounds;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingsFollowingResults;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
readonly final class RecalculateRankingHandler
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private RankingRounds $rankingRounds,
        private MessageBusInterface $messageBus,
        private RankingsFollowingResults $rankingsFollowingResults,
    ) {
    }

    public function __invoke(RecalculateRanking $message): void
    {
        try {
            $league = $this->repository->ranking($message->leagueId);
        } catch (LeagueNotFound) {
            return;
        }

        // The first run of a new ranking: from now on its events are followed
        $this->rankingsFollowingResults->rankingsExist();

        if ($this->rankingRounds->countAgain($league)) {
            $this->messageBus->dispatch(new AnnounceRankingChange($message->leagueId), [new DispatchAfterCurrentBusStamp()]);
        }
    }
}
