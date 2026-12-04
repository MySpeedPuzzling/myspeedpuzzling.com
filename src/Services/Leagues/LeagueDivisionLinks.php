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
 * rows and ids only; removed teams do not count until they are restored.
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

            $teamsOf[$participantId][(string) ($divisions[$entrantId] ?? '')][$entrantId] = true;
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
}
