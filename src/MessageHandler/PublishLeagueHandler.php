<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\PublishLeague;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class PublishLeagueHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     */
    public function __invoke(PublishLeague $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $league->publish($this->clock->now());
    }
}
