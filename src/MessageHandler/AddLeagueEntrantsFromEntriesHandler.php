<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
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
 * "Add as a new team" (docs/features/leagues/README.md "Who is which team"): a team per item - its entry and the entries
 * grouped with it; their people get a `linked` link to it, a team row without people gets an entry override instead.
 * Everything is checked first - a refused message creates no team. Idempotent: an item whose people all play for a team
 * of its division already (the same form sent twice) adds nothing.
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
     *
     * @return int the teams added
     */
    public function __invoke(AddLeagueEntrantsFromEntries $message): int
    {
        $league = $this->leagueRepository->get($message->leagueId);

        $now = $this->clock->now();
        $by = $message->actingPlayerId !== null ? $this->playerRepository->get($message->actingPlayerId) : null;
        $seen = [];
        $planned = [];
        $divisionOf = [];
        $added = [];
        $linkedIn = $this->linkedDivisions($league);

        foreach ($message->teams as $item) {
            $division = $this->placement->division($league, $item->divisionId);
            // Divisions from the event: a person is one team for the whole league (LeagueDivisionLinks)
            $divisionKey = $league->divisionsFromEvent() ? '' : (string) $division?->id->toString();
            /** @var array<string, CompetitionParticipant> $people */
            $people = [];
            $rows = [];

            foreach ([$item->entry, ...$item->alsoEntries] as $entry) {
                $entryKey = $entry->toString();

                if (isset($seen[$entryKey])) {
                    throw new LeagueInputRefused('entry', LeagueInputRefused::DUPLICATE);
                }

                $seen[$entryKey] = true;
                [$participantRound, $team] = $this->leagueEntries->inLeague($league, $entry);
                $entryPeople = $this->leagueEntries->people($participantRound, $team);

                foreach ($entryPeople as $person) {
                    $people[$person->id->toString()] = $person;
                }

                // A team row without people counts through an override - unless one already names a team
                if ($entryPeople === [] && $this->leagueEntryLinkRepository->findOfEntry($league, $entry)?->entrant === null) {
                    $rows[] = [$entry, $participantRound, $team];
                }
            }

            // Sent again (a double click, a reloaded form): everybody of it already plays for a team of the division and
            // no row waits for an override - nothing to add, never a second team
            if ($rows === [] && ($people === [] || array_all(array_keys($people), static fn (string $id): bool => isset($linkedIn[$id][$divisionKey])))) {
                continue;
            }

            $entrant = new LeagueEntrant(
                id: $item->entrantId,
                league: $league,
                name: League::cleanName($item->name, 'name', LeagueEntrant::NAME_MAX_LENGTH),
                source: LeagueEntrantSource::Manual,
                createdAt: $now,
                division: $division,
                group: $this->placement->group($league, $item->groupId),
            );
            $divisionOf[$entrant->id->toString()] = $entrant->division?->id->toString();

            foreach ($people as $person) {
                $added[] = [$person->id->toString(), $entrant->id->toString()];
            }

            $planned[] = [$entrant, array_values($people), $rows];
        }

        if ($this->leagueEntrantRepository->countOfLeague($league) + count($planned) > League::MAX_ENTRANTS) {
            throw new LeagueInputRefused('entrants', LeagueInputRefused::TOO_MANY);
        }

        $this->divisionLinks->assertOneTeamPerDivision($league, divisionOf: $divisionOf, added: $added);

        foreach ($planned as [$entrant, $people, $rows]) {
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

            // A team row without people counts through its entry alone - an override it had already now names the team
            foreach ($rows as [$entry, $participantRound, $team]) {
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

        return count($planned);
    }

    /**
     * participant id => the divisions ('' = a league without) it already has a linked team in (removed teams left out).
     *
     * @return array<string, array<string, true>>
     */
    private function linkedDivisions(League $league): array
    {
        $linked = [];

        foreach ($this->leagueEntrantLinkRepository->ofLeague($league) as $link) {
            if ($link->kind === LeagueLinkKind::Linked && $link->entrant->isRemoved() === false) {
                $linked[$link->participant->id->toString()][$league->divisionsFromEvent() ? '' : (string) $link->entrant->division?->id->toString()] = true;
            }
        }

        return $linked;
    }
}
