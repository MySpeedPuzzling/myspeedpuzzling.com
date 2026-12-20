<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\RankingPairNotFound;
use SpeedPuzzling\Web\Message\AnswerRankingEventPair;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingPeople;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AnswerRankingEventPairHandler
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private RankingPeople $people,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws RankingPairNotFound
     */
    public function __invoke(AnswerRankingEventPair $message): void
    {
        $league = $this->repository->ranking($message->leagueId);
        $this->repository->eventPair($league, $message->pairId)->answered($message->answer);
        $this->people->settle($league, $this->repository->points($league));
        $league->rankingChanged($this->clock->now());
    }
}
