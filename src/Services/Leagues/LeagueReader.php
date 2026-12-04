<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\LeagueGroup;
use SpeedPuzzling\Web\Entity\LeagueWeek;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueGroupRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRepository;
use SpeedPuzzling\Web\Results\League\LeagueDivisionInput;
use SpeedPuzzling\Web\Results\League\LeagueEntrantInput;
use SpeedPuzzling\Web\Results\League\LeagueGroupInput;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Results\League\LeagueWeekInput;

/**
 * Reads a league for its pages, JSON and API (docs/features/leagues/README.md "Contract"):
 * - organiserView(): everything recorded, with the warnings and the entries not in the league yet;
 * - publicView(): only published rounds of publicly visible events, entries through OfficialEntrantsView (viewer's
 *   blocklist and private profiles applied, `asGuest` = the cacheable guest view), no warnings, hidden rows dropped
 *   after ranking. A league that is not public is LeagueNotFound.
 *
 * CONTRACT STUB (package F): the league and its structure from the repositories, no entries - so every table is empty;
 * publicView() checks only that the league is published (not its home's visibility). Package CORE replaces the bodies
 * (queries GetLeagueStructure, GetLeagueParticipantEntrants, …) and keeps the signatures.
 */
readonly class LeagueReader
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueDivisionRepository $leagueDivisionRepository,
        private LeagueGroupRepository $leagueGroupRepository,
        private LeagueWeekRepository $leagueWeekRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
    ) {
    }

    /**
     * @throws LeagueNotFound
     */
    public function organiserView(string $leagueId): LeagueView
    {
        return $this->view($this->leagueRepository->get($leagueId));
    }

    /**
     * @throws LeagueNotFound also for a league that is not public
     */
    public function publicView(string $leagueId, null|string $viewerPlayerId, bool $asGuest = false): LeagueView
    {
        $league = $this->leagueRepository->get($leagueId);

        if ($league->isPublished() === false) {
            throw new LeagueNotFound();
        }

        return $this->view($league);
    }

    private function view(League $league): LeagueView
    {
        $weeks = array_map(static fn (LeagueWeek $week): LeagueWeekInput => new LeagueWeekInput(
            id: $week->id->toString(),
            position: $week->position,
            name: $week->name,
            countsAtAll: $week->counts,
            counted: false,
            startsOn: $week->startsOn,
        ), $this->leagueWeekRepository->ofLeague($league));
        $divisions = array_map(static fn (LeagueDivision $division): LeagueDivisionInput => new LeagueDivisionInput($division->id->toString(), $division->name), $this->leagueDivisionRepository->ofLeague($league));
        $groups = array_map(static fn (LeagueGroup $group): LeagueGroupInput => new LeagueGroupInput($group->id->toString(), $group->name), $this->leagueGroupRepository->ofLeague($league));
        $entrants = [];

        foreach ($this->leagueEntrantRepository->ofLeague($league) as $entrant) {
            $entrants[$entrant->id->toString()] = self::entrantInput($entrant);
        }

        $rules = $league->rules();

        return new LeagueView(
            leagueId: $league->id->toString(),
            name: $league->name,
            slug: $league->slug,
            category: $league->category,
            description: $league->description,
            rules: $rules,
            seriesId: $league->series?->id->toString(),
            organizationId: $league->organization?->id->toString(),
            published: $league->isPublished(),
            weeks: $weeks,
            divisions: $divisions,
            groups: $groups,
            entrants: $entrants,
            result: LeagueCalculator::compute($rules, new LeagueInput($weeks, $divisions, $groups, $entrants, [])),
        );
    }

    private static function entrantInput(LeagueEntrant $entrant): LeagueEntrantInput
    {
        return new LeagueEntrantInput($entrant->id->toString(), $entrant->name, $entrant->division?->id->toString(), $entrant->group?->id->toString());
    }
}
