<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use SpeedPuzzling\Web\Results\League\LeagueEntryResolution;

/**
 * Who is which team (docs/features/leagues/README.md "Who is which team", plan §3.3, J6) - pure, built from one read
 * (GetLeagueParticipantEntrants) and asked per entry. Nothing links by name.
 *
 * A participant's team in a division, first match wins: (a) its `linked` link to a team of that division; (b) its
 * ticket (trimmed + lower-cased external id) = a ticket of a team of that division; (c) the same MSP player as a
 * participant whose (a) non-substitute link or (b) ticket gives a team of that division - one level, never transitive.
 * A `refused` link vetoes (b) and (c) for that pair. Removed teams resolve like any other - the entry is then left out.
 *
 * An entry (resolve()): (0) its entry override wins - a team (+ substitute, + a week) or "not in this league"; else the
 * union over its members of their teams, where a member with a team in a division the round is mapped to that week
 * counts only for those, and any other member counts with all its teams: exactly one team → it (marked a substitute
 * only by an explicit substitute link), outside the mapped divisions → wrong division; two or more → a conflict; none
 * → unlinked. A pair/team row without people resolves only through (0).
 *
 * With divisions from the event (`oneTeamPerLeague`, moving-divisions.md Part 1 "Who is who") a person is one team for
 * the whole league: every team counts as one division for (a)-(c), and a team is never in the "wrong" division - the
 * result's division is the event's, not the team's.
 */
final readonly class LeagueIdentity
{
    /**
     * @var array<string, list<string>> player id => the teams its participants resolve to by (a) non-substitute or (b)
     */
    private array $playerTeams;

    /**
     * @var array<string, list<string>> the same by confirmed links alone
     */
    private array $confirmedPlayerTeams;

    /**
     * @var array<string, list<string>> team id => its linked participants whose link is nobody's but the player's word
     */
    private array $unconfirmed;

    /**
     * @param array<string, array{playerId: null|string, ticket: null|string, confirmed?: bool}> $participants by participant id (lower case);
     *     confirmed = more than the player's own word links them (ParticipantLinkMethod::isConfirmed())
     * @param list<array{participantId: string, entrantId: string, linked: bool, substitute: bool}> $links
     * @param array<string, string> $tickets ticket key => team id
     * @param array<string, array{entrantId: null|string, substitute: bool, weekId: null|string}> $entryLinks by entry ref (`participant_round:<id>` / `team:<id>`)
     * @param array<string, array{divisionId: null|string, removed: bool}> $teams by id
     */
    public function __construct(
        private array $participants,
        private array $links,
        private array $tickets,
        private array $entryLinks,
        private array $teams,
        private bool $oneTeamPerLeague = false,
    ) {
        $playerTeams = [];
        $confirmed = [];
        $unconfirmed = [];

        foreach ($participants as $participantId => $participant) {
            if ($participant['playerId'] === null) {
                continue;
            }

            foreach ($this->baseTeams((string) $participantId) as $entrantId) {
                $playerTeams[$participant['playerId']][$entrantId] = true;

                if ($participant['confirmed'] ?? false) {
                    $confirmed[$participant['playerId']][$entrantId] = true;
                } else {
                    $unconfirmed[$entrantId][] = (string) $participantId;
                }
            }
        }

        $this->playerTeams = array_map(static fn (array $teams): array => array_map(strval(...), array_keys($teams)), $playerTeams);
        $this->confirmedPlayerTeams = array_map(static fn (array $teams): array => array_map(strval(...), array_keys($teams)), $confirmed);
        $this->unconfirmed = $unconfirmed;
    }

    /**
     * @param list<string> $participantIds the entry's people (lower case)
     * @param list<null|string> $divisionIds the league divisions its round is mapped to in the week ([null] = a league without divisions)
     */
    public function resolve(string $entryRef, array $participantIds, array $divisionIds): LeagueEntryResolution
    {
        $override = $this->entryLinks[strtolower($entryRef)] ?? null;

        if ($override !== null) {
            if ($override['entrantId'] === null) {
                return new LeagueEntryResolution(LeagueEntryResolution::NOT_IN_LEAGUE);
            }

            return $this->team($override['entrantId'], $override['substitute'], $divisionIds, [], $override['weekId']);
        }

        $union = [];
        /** @var array<string, bool> $substituteOf team id => any member is its substitute */
        $substituteOf = [];
        /** @var list<array<string, true>> $memberSets each linked member's teams */
        $memberSets = [];
        $unlinked = [];

        foreach ($participantIds as $participantId) {
            $teams = $this->teamsOf(strtolower($participantId));

            if ($teams === []) {
                $unlinked[] = strtolower($participantId);

                continue;
            }

            $inMapped = array_filter($teams, fn (array $team): bool => $this->inDivisions($team['entrantId'], $divisionIds));
            $set = [];

            foreach ($inMapped !== [] ? $inMapped : $teams as $team) {
                $union[$team['entrantId']] = true;
                $set[$team['entrantId']] = true;
                $substituteOf[$team['entrantId']] = ($substituteOf[$team['entrantId']] ?? false) || $team['substitute'];
            }

            $memberSets[] = $set;
        }

        // Several teams: the one every linked member shares wins (a shared round mapped to two divisions, where one
        // member has a team in each) - else a conflict
        if (count($union) > 1) {
            $shared = count($memberSets) > 1 ? array_intersect_key(...$memberSets) : [];

            if (count($shared) !== 1) {
                return new LeagueEntryResolution(LeagueEntryResolution::CONFLICT, conflictEntrantIds: array_map(strval(...), array_keys($union)));
            }

            $union = $shared;
        }

        if ($union === []) {
            return new LeagueEntryResolution(LeagueEntryResolution::UNLINKED, unlinkedParticipantIds: $unlinked);
        }

        $entrantId = (string) array_key_first($union);

        return $this->team($entrantId, $substituteOf[$entrantId] ?? false, $divisionIds, $unlinked, null);
    }

    /**
     * Every team a participant resolves to, one per division at most for (a), by (a) → (b) → (c) per division.
     *
     * @return list<array{entrantId: string, substitute: bool}>
     */
    public function teamsOf(string $participantId): array
    {
        $participant = $this->participants[$participantId] ?? null;
        /** @var array<string, list<array{entrantId: string, substitute: bool}>> $byDivision */
        $byDivision = [];
        $refused = [];

        foreach ($this->links as $link) {
            if ($link['participantId'] !== $participantId || !isset($this->teams[$link['entrantId']])) {
                continue;
            }

            if ($link['linked'] === false) {
                $refused[$link['entrantId']] = true;

                continue;
            }

            $byDivision[$this->divisionKey($link['entrantId'])][] = ['entrantId' => $link['entrantId'], 'substitute' => $link['substitute']];
        }

        /** @var array<string, list<string>> $derived */
        $derived = [];
        $ticketTeam = $participant !== null && $participant['ticket'] !== null ? $this->tickets[$participant['ticket']] ?? null : null;

        if ($ticketTeam !== null && isset($this->teams[$ticketTeam]) && !isset($refused[$ticketTeam])) {
            $derived[$this->divisionKey($ticketTeam)][] = $ticketTeam;
        }

        if ($participant !== null && $participant['playerId'] !== null) {
            foreach ($this->playerTeams[$participant['playerId']] ?? [] as $entrantId) {
                $division = $this->divisionKey($entrantId);

                // (c) only where (b) found nothing in that division
                if (!isset($refused[$entrantId]) && ($ticketTeam === null || $this->divisionKey($ticketTeam) !== $division)) {
                    $derived[$division][] = $entrantId;
                }
            }
        }

        foreach ($derived as $division => $entrantIds) {
            if (isset($byDivision[$division])) {
                continue;
            }

            foreach (array_unique($entrantIds) as $entrantId) {
                $byDivision[$division][] = ['entrantId' => $entrantId, 'substitute' => false];
            }
        }

        return array_merge(...array_values($byDivision));
    }

    /**
     * The participants who are live teams of two or more divisions as the league reads now - an explicit link, the
     * ticket or the same MSP player (teamsOf(); a substitute link counts, as LeagueDivisionLinks counts it - in event mode
     * the person would be one team only) - what switching to divisions from the event refuses (moving-divisions.md
     * Part 1). Only meaningful while divisions come from the team.
     *
     * @return array<string, list<string>> participant id => its team ids, by participant id
     */
    public function participantsInSeveralDivisions(): array
    {
        $several = [];

        foreach (array_keys($this->participants) as $participantId) {
            $teams = [];

            foreach ($this->teamsOf((string) $participantId) as $team) {
                if (($this->teams[$team['entrantId']]['removed'] ?? true) === false) {
                    $teams[$team['entrantId']] = $this->divisionKey($team['entrantId']);
                }
            }

            if (count(array_unique($teams)) > 1) {
                $ids = array_map(strval(...), array_keys($teams));
                sort($ids);
                $several[(string) $participantId] = $ids;
            }
        }

        ksort($several);

        return $several;
    }

    /**
     * The teams whose own secrets a player may be told, whichever event says so: an organiser's link or the ticket, (a)
     * non-substitute and (b) - somebody who only stood in once is not one of the team. A name the player merely picked from
     * an event's list does not count: anybody could pick a rival's. Removed teams are left out.
     *
     * @return list<string>
     */
    public function confirmedTeamsOfPlayer(string $playerId): array
    {
        return array_values(array_filter($this->confirmedPlayerTeams[strtolower($playerId)] ?? [], fn (string $entrantId): bool => ($this->teams[$entrantId]['removed'] ?? true) === false));
    }

    public function hasConfirmedPlayer(string $entrantId): bool
    {
        return array_any($this->confirmedPlayerTeams, static fn (array $teams): bool => in_array($entrantId, $teams, true));
    }

    /**
     * The teams that have linked players but not one confirmed, with the participants an organiser can confirm. Removed
     * teams are left out.
     *
     * @return array<string, list<string>> team id => participant ids
     */
    public function participantsToConfirm(): array
    {
        return array_filter(
            $this->unconfirmed,
            fn (string $entrantId): bool => ($this->teams[$entrantId]['removed'] ?? true) === false && $this->hasConfirmedPlayer($entrantId) === false,
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Every player linked to one of the team's people, confirmed or not.
     *
     * @return list<string>
     */
    public function playersOfTeam(string $entrantId): array
    {
        return array_map(strval(...), array_keys(array_filter($this->playerTeams, static fn (array $teams): bool => in_array($entrantId, $teams, true))));
    }

    /**
     * (a) non-substitute and (b) of one participant - what seeds (c) for its MSP player.
     *
     * @return list<string>
     */
    private function baseTeams(string $participantId): array
    {
        $teams = [];
        $refused = [];

        foreach ($this->links as $link) {
            if ($link['participantId'] !== $participantId) {
                continue;
            }

            if ($link['linked'] === false) {
                $refused[$link['entrantId']] = true;
            } elseif ($link['substitute'] === false) {
                $teams[$link['entrantId']] = true;
            }
        }

        $ticket = $this->participants[$participantId]['ticket'] ?? null;
        $ticketTeam = $ticket !== null ? $this->tickets[$ticket] ?? null : null;

        if ($ticketTeam !== null && !isset($refused[$ticketTeam])) {
            $teams[$ticketTeam] = true;
        }

        return array_values(array_filter(array_map(strval(...), array_keys($teams)), fn (string $entrantId): bool => isset($this->teams[$entrantId])));
    }

    /**
     * @param list<null|string> $divisionIds
     * @param list<string> $unlinked
     */
    private function team(string $entrantId, bool $substitute, array $divisionIds, array $unlinked, null|string $weekId): LeagueEntryResolution
    {
        $team = $this->teams[$entrantId] ?? null;

        if ($team === null) {
            return new LeagueEntryResolution(LeagueEntryResolution::UNLINKED);
        }

        if ($team['removed']) {
            return new LeagueEntryResolution(LeagueEntryResolution::REMOVED_TEAM, $entrantId);
        }

        if ($this->inDivisions($entrantId, $divisionIds) === false) {
            return new LeagueEntryResolution(LeagueEntryResolution::WRONG_DIVISION, $entrantId);
        }

        return new LeagueEntryResolution(LeagueEntryResolution::TEAM, $entrantId, $substitute, $weekId, $unlinked);
    }

    /**
     * @param list<null|string> $divisionIds
     */
    private function inDivisions(string $entrantId, array $divisionIds): bool
    {
        if ($this->oneTeamPerLeague) {
            return true;
        }

        $division = $this->divisionKey($entrantId);

        foreach ($divisionIds as $divisionId) {
            if (strtolower((string) $divisionId) === $division) {
                return true;
            }
        }

        return false;
    }

    private function divisionKey(string $entrantId): string
    {
        if ($this->oneTeamPerLeague) {
            return '';
        }

        return strtolower((string) ($this->teams[$entrantId]['divisionId'] ?? ''));
    }
}
