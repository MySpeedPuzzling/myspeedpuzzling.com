<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\UnpublishLeague;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class UnpublishLeagueHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
    ) {
    }

    /**
     * @throws LeagueNotFound
     */
    public function __invoke(UnpublishLeague $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $league->unpublish();
    }
}
