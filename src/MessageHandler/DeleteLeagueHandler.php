<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\DeleteLeague;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class DeleteLeagueHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
    ) {
    }

    /**
     * @throws LeagueNotFound
     */
    public function __invoke(DeleteLeague $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $this->leagueRepository->delete($league);
    }
}
