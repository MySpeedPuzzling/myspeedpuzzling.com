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
        $this->repository->ranking($message->leagueId)->showImportedNames($this->clock->now());
    }
}
