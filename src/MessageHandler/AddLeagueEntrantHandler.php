<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Exceptions\LeagueExternalIdTaken;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\AddLeagueEntrant;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueEntrantPlacement;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AddLeagueEntrantHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
        private LeagueEntrantPlacement $placement,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueInputRefused
     * @throws LeagueExternalIdTaken
     */
    public function __invoke(AddLeagueEntrant $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);

        if ($this->leagueEntrantRepository->countOfLeague($league) >= League::MAX_ENTRANTS) {
            throw new LeagueInputRefused('entrants', LeagueInputRefused::TOO_MANY);
        }

        $now = $this->clock->now();
        $entrant = new LeagueEntrant(
            id: $message->entrantId,
            league: $league,
            name: League::cleanName($message->name, 'name', LeagueEntrant::NAME_MAX_LENGTH),
            source: $message->source,
            createdAt: $now,
            division: $this->placement->division($league, $message->divisionId),
            group: $this->placement->group($league, $message->groupId),
        );
        $tickets = $this->placement->tickets($league, $message->externalIds, null);

        $this->leagueEntrantRepository->save($entrant);
        $this->placement->addTickets($entrant, $tickets, $now);
    }
}
