<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\LeagueEntrantTicket;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\UpsertLeagueEntrants;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantTicketRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Results\League\LeagueEntrantsUpserted;
use SpeedPuzzling\Web\Services\Leagues\LeagueDivisionLinks;
use SpeedPuzzling\Web\Services\Leagues\LeagueEntrantPlacement;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Teams by ticket (a roster import, the internal API): a re-import creates only the late sign-ups and duplicates
 * nothing. A row matching one team gives it the new name when it changed and the row's new tickets; its division and
 * side are filled only when it has none. A row matching a removed team (a tombstone) or two teams is skipped and
 * reported.
 */
#[AsMessageHandler]
readonly final class UpsertLeagueEntrantsHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
        private LeagueEntrantTicketRepository $leagueEntrantTicketRepository,
        private LeagueEntrantPlacement $placement,
        private LeagueDivisionLinks $divisionLinks,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueInputRefused nothing is written then
     * @throws LeagueLinkRefused a filled division would give a person two teams in it - nothing is written then
     */
    public function __invoke(UpsertLeagueEntrants $message): LeagueEntrantsUpserted
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $holders = [];

        foreach ($this->leagueEntrantTicketRepository->ofLeague($league) as $ticket) {
            $holders[$ticket->externalId] = $ticket->entrant;
        }

        $count = $this->leagueEntrantRepository->countOfLeague($league);
        $seen = [];
        $updates = [];
        $creates = [];
        $divisionOf = [];
        $skippedRemoved = [];
        $skippedConflicting = [];
        $now = $this->clock->now();

        // Every row is checked before anything changes - a refused import leaves no team half changed behind
        foreach ($message->entrants as $row) {
            $keys = [];
            $firstTicket = null;

            foreach ($row->externalIds as $externalId) {
                $key = LeagueEntrant::externalIdKey($externalId);

                if ($key === '') {
                    continue;
                }

                if (mb_strlen($key) > LeagueEntrantTicket::EXTERNAL_ID_MAX_LENGTH) {
                    throw new LeagueInputRefused('externalIds', LeagueInputRefused::TOO_LONG);
                }

                if (isset($seen[$key])) {
                    throw new LeagueInputRefused('externalIds', LeagueInputRefused::DUPLICATE);
                }

                $seen[$key] = true;
                $keys[$key] = true;
                $firstTicket ??= trim($externalId);
            }

            if ($keys === [] || $firstTicket === null) {
                throw new LeagueInputRefused('externalIds', LeagueInputRefused::EMPTY);
            }

            $keys = array_map(strval(...), array_keys($keys));
            $name = League::cleanName($row->name, 'name', LeagueEntrant::NAME_MAX_LENGTH);
            $matched = [];

            foreach ($keys as $key) {
                if (isset($holders[$key])) {
                    $matched[$holders[$key]->id->toString()] = $holders[$key];
                }
            }

            if (count($matched) > 1) {
                $skippedConflicting[] = $firstTicket;

                continue;
            }

            $entrant = array_values($matched)[0] ?? null;

            if ($entrant !== null && $entrant->isRemoved()) {
                $skippedRemoved[] = $firstTicket;

                continue;
            }

            if ($entrant !== null) {
                // The organiser's division and side are never cleared or overwritten - only filled
                $division = $entrant->division ?? ($row->divisionId !== null ? $this->placement->division($league, $row->divisionId) : null);
                $group = $entrant->group ?? $this->placement->group($league, $row->groupId);
                $newKeys = array_values(array_filter($keys, static fn (string $key): bool => !isset($holders[$key])));

                if ($entrant->division === null && $division !== null) {
                    $divisionOf[$entrant->id->toString()] = $division->id->toString();
                }

                if (count($this->leagueEntrantTicketRepository->ofEntrant($entrant)) + count($newKeys) > LeagueEntrant::MAX_TICKETS) {
                    throw new LeagueInputRefused('externalIds', LeagueInputRefused::TOO_MANY);
                }

                $updates[] = [$entrant, $name, $division, $group, $newKeys];

                continue;
            }

            if (++$count > League::MAX_ENTRANTS) {
                throw new LeagueInputRefused('entrants', LeagueInputRefused::TOO_MANY);
            }

            if (count($keys) > LeagueEntrant::MAX_TICKETS) {
                throw new LeagueInputRefused('externalIds', LeagueInputRefused::TOO_MANY);
            }

            $creates[] = [new LeagueEntrant(
                id: Uuid::uuid7(),
                league: $league,
                name: $name,
                source: $message->source,
                createdAt: $now,
                division: $this->placement->division($league, $row->divisionId),
                group: $this->placement->group($league, $row->groupId),
            ), $keys];
        }

        if ($divisionOf !== []) {
            $this->divisionLinks->assertOneTeamPerDivision($league, divisionOf: $divisionOf);
        }

        foreach ($updates as [$entrant, $name, $division, $group, $newKeys]) {
            // The name follows the roster on purpose (unlike division and side, which are only filled): the ticketing
            // export is where the team names itself; an organiser's rename lasts until the next import of that team
            if ($entrant->name !== $name) {
                $entrant->rename($name);
            }

            $entrant->placeIn($division, $group);
            $this->placement->addTickets($entrant, $newKeys, $now);
        }

        foreach ($creates as [$entrant, $keys]) {
            $this->leagueEntrantRepository->save($entrant);
            $this->placement->addTickets($entrant, $keys, $now);
        }

        return new LeagueEntrantsUpserted(count($creates), count($updates), $skippedRemoved, $skippedConflicting);
    }
}
