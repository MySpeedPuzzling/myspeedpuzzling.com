<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\ShowRankingImportedNames;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ShowRankingImportedNamesHandler
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     */
    public function __invoke(ShowRankingImportedNames $message): void
    {
        $league = $this->repository->ranking($message->leagueId);
        $this->repository->import($league, $message->importId)?->showNames($message->shown, $this->clock->now());
        $league->rankingChanged($this->clock->now());
    }
}
