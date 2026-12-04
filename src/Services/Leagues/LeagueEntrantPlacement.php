<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\LeagueEntrantTicket;
use SpeedPuzzling\Web\Entity\LeagueGroup;
use SpeedPuzzling\Web\Exceptions\LeagueExternalIdTaken;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantTicketRepository;
use SpeedPuzzling\Web\Repository\LeagueGroupRepository;

/**
 * A league team's division, side and tickets as the team writes check them: the division is required once the league
 * has divisions (and refused while it has none), a ticket is unique per league with case and outer spaces ignored.
 */
readonly final class LeagueEntrantPlacement
{
    public function __construct(
        private LeagueDivisionRepository $leagueDivisionRepository,
        private LeagueGroupRepository $leagueGroupRepository,
        private LeagueEntrantTicketRepository $leagueEntrantTicketRepository,
    ) {
    }

    /**
     * @throws LeagueInputRefused
     */
    public function division(League $league, null|string $divisionId): null|LeagueDivision
    {
        $divisions = $this->leagueDivisionRepository->ofLeague($league);

        if ($divisions === []) {
            return $divisionId === null ? null : throw new LeagueInputRefused('divisionId', LeagueInputRefused::DIVISION_NOT_ALLOWED);
        }

        if ($divisionId === null) {
            throw new LeagueInputRefused('divisionId', LeagueInputRefused::DIVISION_REQUIRED);
        }

        foreach ($divisions as $division) {
            if ($division->id->toString() === strtolower($divisionId)) {
                return $division;
            }
        }

        throw new LeagueInputRefused('divisionId', LeagueInputRefused::UNKNOWN);
    }

    /**
     * @throws LeagueInputRefused
     */
    public function group(League $league, null|string $groupId): null|LeagueGroup
    {
        if ($groupId === null) {
            return null;
        }

        return $this->leagueGroupRepository->findOfLeague($league, $groupId)
            ?? throw new LeagueInputRefused('groupId', LeagueInputRefused::UNKNOWN);
    }

    /**
     * The team's tickets as stored (LeagueEntrant::externalIdKey(), blanks and repeats dropped), each free in the league
     * - the team's own count as free; a removed team's still hold theirs.
     *
     * @param list<string> $externalIds
     *
     * @return list<string>
     *
     * @throws LeagueInputRefused
     * @throws LeagueExternalIdTaken
     */
    public function tickets(League $league, array $externalIds, null|LeagueEntrant $own): array
    {
        $keys = [];

        foreach ($externalIds as $externalId) {
            $key = LeagueEntrant::externalIdKey($externalId);

            if ($key === '') {
                continue;
            }

            if (mb_strlen($key) > LeagueEntrantTicket::EXTERNAL_ID_MAX_LENGTH) {
                throw new LeagueInputRefused('externalIds', LeagueInputRefused::TOO_LONG);
            }

            $holder = $this->leagueEntrantTicketRepository->entrantOf($league, $key);

            if ($holder !== null && ($own === null || $holder->id->equals($own->id) === false)) {
                throw new LeagueExternalIdTaken(trim($externalId));
            }

            $keys[$key] = true;
        }

        if (count($keys) > LeagueEntrant::MAX_TICKETS) {
            throw new LeagueInputRefused('externalIds', LeagueInputRefused::TOO_MANY);
        }

        return array_map(strval(...), array_keys($keys));
    }

    /**
     * Makes the team's tickets exactly `$keys` (from tickets()): adds the missing ones, deletes the others.
     *
     * @param list<string> $keys
     */
    public function replaceTickets(LeagueEntrant $entrant, array $keys, DateTimeImmutable $now): void
    {
        $wanted = array_fill_keys($keys, true);

        foreach ($this->leagueEntrantTicketRepository->ofEntrant($entrant) as $ticket) {
            if (isset($wanted[$ticket->externalId])) {
                unset($wanted[$ticket->externalId]);
            } else {
                $this->leagueEntrantTicketRepository->delete($ticket);
            }
        }

        $this->addTickets($entrant, array_map(strval(...), array_keys($wanted)), $now);
    }

    /**
     * @param list<string> $keys from tickets(), not held by the team yet
     */
    public function addTickets(LeagueEntrant $entrant, array $keys, DateTimeImmutable $now): void
    {
        foreach ($keys as $key) {
            $this->leagueEntrantTicketRepository->save(new LeagueEntrantTicket(Uuid::uuid7(), $entrant->league, $entrant, $key, $now));
        }
    }
}
