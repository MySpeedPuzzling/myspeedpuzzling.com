<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Repository\LeagueEntrantLinkRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Value\League\LeagueLinkKind;

/**
 * One linked team per person per league division (docs/features/leagues/README.md "Who is which team"): a person may
 * play for a team in each division, never for two in one. The team writes that move links or divisions (edit, upsert,
 * merge, restore, teams from entries) check the league as it would be after the change. Works on the league's own link
 * rows and ids only; removed teams do not count until they are restored. With divisions from the event
 * (moving-divisions.md Part 1) one team per person for the whole league - every team counts as one division.
 */
readonly final class LeagueDivisionLinks
{
    public function __construct(
        private LeagueEntrantRepository $leagueEntrantRepository,
        private LeagueEntrantLinkRepository $leagueEntrantLinkRepository,
    ) {
    }

    /**
     * @param array<string, null|string> $divisionOf team id => its division id after the change (also for a team the
     *                                               change creates); a team not named keeps its division
     * @param list<array{string, string}> $added linked [participant id, team id] pairs the change adds
     * @param array<string, true> $gone team ids whose links leave with the change (merged away)
     * @param array<string, true> $restored removed team ids the change brings back
     *
     * @throws LeagueLinkRefused TWO_TEAMS_IN_DIVISION, naming the participants
     */
    public function assertOneTeamPerDivision(League $league, array $divisionOf = [], array $added = [], array $gone = [], array $restored = []): void
    {
        $divisions = [];
        $removed = [];
        $oneTeamPerLeague = $league->divisionsFromEvent();

        foreach ($this->leagueEntrantRepository->ofLeague($league) as $entrant) {
            $id = $entrant->id->toString();
            $divisions[$id] = $entrant->division?->id->toString();

            if ($entrant->isRemoved() && !isset($restored[$id])) {
                $removed[$id] = true;
            }
        }

        foreach ($divisionOf as $id => $divisionId) {
            $divisions[strtolower($id)] = $divisionId === null ? null : strtolower($divisionId);
        }

        $pairs = $added;

        foreach ($this->leagueEntrantLinkRepository->ofLeague($league) as $link) {
            if ($link->kind === LeagueLinkKind::Linked) {
                $pairs[] = [$link->participant->id->toString(), $link->entrant->id->toString()];
            }
        }

        $teamsOf = [];

        foreach ($pairs as [$participantId, $entrantId]) {
            $participantId = strtolower($participantId);
            $entrantId = strtolower($entrantId);

            if (isset($gone[$entrantId]) || isset($removed[$entrantId])) {
                continue;
            }

            $teamsOf[$participantId][$oneTeamPerLeague ? '' : (string) ($divisions[$entrantId] ?? '')][$entrantId] = true;
        }

        $conflicts = [];

        foreach ($teamsOf as $participantId => $byDivision) {
            foreach ($byDivision as $teams) {
                if (count($teams) > 1) {
                    $conflicts[] = (string) $participantId;

                    break;
                }
            }
        }

        if ($conflicts !== []) {
            sort($conflicts);

            throw new LeagueLinkRefused(LeagueLinkRefused::TWO_TEAMS_IN_DIVISION, $conflicts);
        }
    }

    /**
     * The people linked to teams of two or more divisions (live teams only) - switching to divisions from the event is
     * refused while there is one (moving-divisions.md Part 1).
     *
     * @return array<string, list<string>> participant id => its team ids (two or more), by participant id
     */
    public function teamsInSeveralDivisions(League $league): array
    {
        $live = [];

        foreach ($this->leagueEntrantRepository->ofLeague($league) as $entrant) {
            if ($entrant->isRemoved() === false) {
                $live[$entrant->id->toString()] = true;
            }
        }

        $teamsOf = [];

        foreach ($this->leagueEntrantLinkRepository->ofLeague($league) as $link) {
            $entrantId = $link->entrant->id->toString();

            if ($link->kind === LeagueLinkKind::Linked && isset($live[$entrantId])) {
                $teamsOf[$link->participant->id->toString()][$entrantId] = true;
            }
        }

        $several = [];

        foreach ($teamsOf as $participantId => $teams) {
            if (count($teams) > 1) {
                $ids = array_map(strval(...), array_keys($teams));
                sort($ids);
                $several[(string) $participantId] = $ids;
            }
        }

        ksort($several);

        return $several;
    }
}
