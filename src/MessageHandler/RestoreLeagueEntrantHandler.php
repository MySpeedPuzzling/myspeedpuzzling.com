<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\RestoreLeagueEntrant;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueDivisionLinks;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Brings a removed team back with the links and tickets it kept - unless one of its people has been linked to another
 * team of its division since. A team that is not removed stays as it is.
 */
#[AsMessageHandler]
readonly final class RestoreLeagueEntrantHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
        private LeagueDivisionLinks $divisionLinks,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueEntrantNotFound
     * @throws LeagueLinkRefused
     */
    public function __invoke(RestoreLeagueEntrant $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $entrant = $this->leagueEntrantRepository->getOfLeague($league, $message->entrantId);

        if ($entrant->isRemoved() === false) {
            return;
        }

        $this->divisionLinks->assertOneTeamPerDivision($league, restored: [$entrant->id->toString() => true]);
        $entrant->restore();
    }
}
