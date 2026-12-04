<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueExternalIdTaken;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\EditLeagueEntrant;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueEntrantPlacement;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class EditLeagueEntrantHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
        private LeagueEntrantPlacement $placement,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueEntrantNotFound
     * @throws LeagueInputRefused
     * @throws LeagueExternalIdTaken
     */
    public function __invoke(EditLeagueEntrant $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $entrant = $this->leagueEntrantRepository->getOfLeague($league, $message->entrantId);

        $entrant->change(
            League::cleanName($message->name, 'name', LeagueEntrant::NAME_MAX_LENGTH),
            $this->placement->division($league, $message->divisionId),
            $this->placement->group($league, $message->groupId),
            $this->placement->externalId($league, $message->externalId, $entrant),
        );
    }
}
