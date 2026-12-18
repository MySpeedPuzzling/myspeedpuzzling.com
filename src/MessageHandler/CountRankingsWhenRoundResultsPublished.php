<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Events\OfficialRoundResultsPublished;
use SpeedPuzzling\Web\Message\RecalculateRankingRound;
use SpeedPuzzling\Web\Query\GetRankingRounds;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A round's official results were published: the rankings over time of its series and its organization count it, each under
 * its own lock (docs/features/leagues/ranking.md "Lines by themselves").
 */
#[AsMessageHandler]
readonly final class CountRankingsWhenRoundResultsPublished
{
    public function __construct(
        private GetRankingRounds $getRankingRounds,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(OfficialRoundResultsPublished $event): void
    {
        foreach ($this->getRankingRounds->rankingsOfRounds([$event->roundId->toString()]) as $ranking) {
            $this->messageBus->dispatch(new RecalculateRankingRound($ranking['leagueId'], $ranking['roundId']));
        }
    }
}
