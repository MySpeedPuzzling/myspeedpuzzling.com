<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\RemoveLeagueEntrant;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Q13: a hard delete of the team and its links (cascade) - the results stay on the events.
 */
#[AsMessageHandler]
readonly final class RemoveLeagueEntrantHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueEntrantNotFound
     */
    public function __invoke(RemoveLeagueEntrant $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $this->leagueEntrantRepository->delete($this->leagueEntrantRepository->getOfLeague($league, $message->entrantId));
    }
}
