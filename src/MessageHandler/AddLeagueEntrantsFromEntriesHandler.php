<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\LeagueEntrantLink;
use SpeedPuzzling\Web\Entity\LeagueEntryLink;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\AddLeagueEntrantsFromEntries;
use SpeedPuzzling\Web\Repository\LeagueEntrantLinkRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueEntryLinkRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueDivisionLinks;
use SpeedPuzzling\Web\Services\Leagues\LeagueEntrantPlacement;
use SpeedPuzzling\Web\Services\Leagues\LeagueEntries;
use SpeedPuzzling\Web\Value\League\LeagueEntrantSource;
use SpeedPuzzling\Web\Value\League\LeagueLinkKind;
use SpeedPuzzling\Web\Value\League\LeagueLinkVia;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Add as a new team" (docs/features/leagues/README.md "Who is which team"): a team per entry; the entry's people get a
 * `linked` link to it, a team row without people gets an entry override instead. Everything is checked first - a
 * refused message creates no team.
 */
#[AsMessageHandler]
readonly final class AddLeagueEntrantsFromEntriesHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
        private LeagueEntrantLinkRepository $leagueEntrantLinkRepository,
        private LeagueEntryLinkRepository $leagueEntryLinkRepository,
        private PlayerRepository $playerRepository,
        private LeagueEntrantPlacement $placement,
        private LeagueEntries $leagueEntries,
        private LeagueDivisionLinks $divisionLinks,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueInputRefused an unknown entry, division or side; the same entry twice; too many teams
     * @throws LeagueLinkRefused NOT_IN_LEAGUE, TWO_TEAMS_IN_DIVISION
     */
    public function __invoke(AddLeagueEntrantsFromEntries $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);

        if ($this->leagueEntrantRepository->countOfLeague($league) + count($message->teams) > League::MAX_ENTRANTS) {
            throw new LeagueInputRefused('entrants', LeagueInputRefused::TOO_MANY);
        }

        $now = $this->clock->now();
        $by = $message->actingPlayerId !== null ? $this->playerRepository->get($message->actingPlayerId) : null;
        $seen = [];
        $planned = [];
        $divisionOf = [];
        $added = [];

        foreach ($message->teams as $item) {
            $entryKey = $item->entry->toString();

            if (isset($seen[$entryKey])) {
                throw new LeagueInputRefused('entry', LeagueInputRefused::DUPLICATE);
            }

            $seen[$entryKey] = true;
            [$participantRound, $team] = $this->leagueEntries->inLeague($league, $item->entry);
            $entrant = new LeagueEntrant(
                id: $item->entrantId,
                league: $league,
                name: League::cleanName($item->name, 'name', LeagueEntrant::NAME_MAX_LENGTH),
                source: LeagueEntrantSource::Manual,
                createdAt: $now,
                division: $this->placement->division($league, $item->divisionId),
                group: $this->placement->group($league, $item->groupId),
            );
            $people = $this->leagueEntries->people($participantRound, $team);
            $divisionOf[$entrant->id->toString()] = $entrant->division?->id->toString();

            foreach ($people as $person) {
                $added[] = [$person->id->toString(), $entrant->id->toString()];
            }

            $planned[] = [$entrant, $people, $item->entry, $participantRound, $team];
        }

        $this->divisionLinks->assertOneTeamPerDivision($league, divisionOf: $divisionOf, added: $added);

        foreach ($planned as [$entrant, $people, $entry, $participantRound, $team]) {
            $this->leagueEntrantRepository->save($entrant);

            foreach ($people as $person) {
                $this->leagueEntrantLinkRepository->save(new LeagueEntrantLink(
                    id: Uuid::uuid7(),
                    league: $league,
                    entrant: $entrant,
                    participant: $person,
                    kind: LeagueLinkKind::Linked,
                    via: LeagueLinkVia::Organiser,
                    createdAt: $now,
                    createdByPlayer: $by,
                ));
            }

            if ($people !== []) {
                continue;
            }

            // A team row without people counts through its entry alone - an override it had already now names the team
            $existing = $this->leagueEntryLinkRepository->findOfEntry($league, $entry);

            if ($existing !== null) {
                $existing->change($entrant, false, $existing->week, $now, $by);
            } else {
                $this->leagueEntryLinkRepository->save(new LeagueEntryLink(
                    id: Uuid::uuid7(),
                    league: $league,
                    participantRound: $participantRound,
                    team: $team,
                    entrant: $entrant,
                    createdAt: $now,
                    createdByPlayer: $by,
                ));
            }
        }
    }
}
