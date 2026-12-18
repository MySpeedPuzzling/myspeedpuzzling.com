<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\RemoveRankingImport;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingPeople;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemoveRankingImportHandler
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private RankingPeople $rankingPeople,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     */
    public function __invoke(RemoveRankingImport $message): void
    {
        $league = $this->repository->ranking($message->leagueId);
        $import = $this->repository->import($league, $message->importId);

        if ($import === null) {
            return;
        }

        $lines = [];

        foreach ($this->repository->points($league) as $line) {
            if ($line->import === $import) {
                $this->repository->delete($line);
            } else {
                $lines[] = $line;
            }
        }

        $this->repository->delete($import);
        $this->rankingPeople->settle($league, $lines);
        $league->rankingChanged($this->clock->now());
    }
}
