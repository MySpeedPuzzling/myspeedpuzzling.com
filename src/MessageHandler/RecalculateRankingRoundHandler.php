<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\AnnounceRankingChange;
use SpeedPuzzling\Web\Message\RecalculateRankingRound;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingRounds;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
readonly final class RecalculateRankingRoundHandler
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private RankingRounds $rankingRounds,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(RecalculateRankingRound $message): void
    {
        try {
            $league = $this->repository->ranking($message->leagueId);
        } catch (LeagueNotFound) {
            return;
        }

        if ($this->rankingRounds->countAgain($league, [$message->roundId])) {
            $this->messageBus->dispatch(new AnnounceRankingChange($message->leagueId), [new DispatchAfterCurrentBusStamp()]);
        }
    }
}
