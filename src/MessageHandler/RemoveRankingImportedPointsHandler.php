<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\RankingPersonNotFound;
use SpeedPuzzling\Web\Message\RemoveRankingImportedPoints;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingPeople;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemoveRankingImportedPointsHandler
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private RankingPeople $rankingPeople,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws RankingPersonNotFound
     */
    public function __invoke(RemoveRankingImportedPoints $message): void
    {
        $league = $this->repository->ranking($message->leagueId);
        $person = $this->repository->person($league, $message->personId);
        $lines = [];

        foreach ($this->repository->points($league) as $line) {
            if ($line->import !== null && $line->person === $person) {
                $this->repository->delete($line);
            } else {
                $lines[] = $line;
            }
        }

        $this->rankingPeople->settle($league, $lines);
        $league->rankingChanged($this->clock->now());
    }
}
