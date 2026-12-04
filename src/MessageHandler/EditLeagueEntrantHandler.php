<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueExternalIdTaken;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\EditLeagueEntrant;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueDivisionLinks;
use SpeedPuzzling\Web\Services\Leagues\LeagueEntrantPlacement;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class EditLeagueEntrantHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
        private LeagueEntrantPlacement $placement,
        private LeagueDivisionLinks $divisionLinks,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueEntrantNotFound
     * @throws LeagueInputRefused
     * @throws LeagueExternalIdTaken
     * @throws LeagueLinkRefused
     */
    public function __invoke(EditLeagueEntrant $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $entrant = $this->leagueEntrantRepository->getOfLeague($league, $message->entrantId);

        $name = League::cleanName($message->name, 'name', LeagueEntrant::NAME_MAX_LENGTH);
        $division = $this->placement->division($league, $message->divisionId);
        $group = $this->placement->group($league, $message->groupId);
        $tickets = $this->placement->tickets($league, $message->externalIds, $entrant);

        if ($division?->id->toString() !== $entrant->division?->id->toString()) {
            $this->divisionLinks->assertOneTeamPerDivision($league, divisionOf: [$entrant->id->toString() => $division?->id->toString()]);
        }

        $entrant->change($name, $division, $group);
        $this->placement->replaceTickets($entrant, $tickets, $this->clock->now());
    }
}
