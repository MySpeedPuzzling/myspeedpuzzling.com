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
use SpeedPuzzling\Web\Repository\LeagueEntrantTicketRepository;
use SpeedPuzzling\Web\Repository\LeagueGroupRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Results\League\LeagueDivisionInput;
use SpeedPuzzling\Web\Results\League\LeagueEntrantInput;
use SpeedPuzzling\Web\Results\League\LeagueGroupInput;
use SpeedPuzzling\Web\Results\League\LeagueHome;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueResult;
use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Results\League\LeagueViewRound;
use SpeedPuzzling\Web\Results\League\LeagueViewTeam;
use SpeedPuzzling\Web\Results\League\LeagueViewWeek;
use SpeedPuzzling\Web\Results\League\LeagueWeekInput;

/**
 * Reads a league for its pages, JSON and API (docs/features/leagues/README.md "Contract"):
 * - organiserView(): for a viewer with LEAGUE_EDIT (the caller checks it) - the warnings, the entries not in the league
 *   yet, removed teams and the tickets; a round is read as organiser (unpublished results too) only when the viewer may
 *   COMPETITION_EDIT its event (plan §3.4 - rounds of other organisers' events, J16), any other round as public
 *   (published results only), marked `readAsOrganiser = false`. `viewerPlayerId` null = the internal API (trusted);
 * - publicView(): only published rounds of publicly visible events, entries through OfficialEntrantsView (viewer's
 *   blocklist and private profiles applied, `asGuest` = the cacheable guest view), no warnings, no removed teams, no
 *   puzzles of cells, hidden rows dropped after ranking. A league that is not public is LeagueNotFound.
 *
 * CONTRACT STUB (package F): the league, its home, weeks with their rounds and its teams from the repositories, no
 * entries - so every table is empty and no team has people; publicView() checks only that the league is published (not
 * its home's visibility) and lists every round. Package CORE replaces the bodies (queries GetLeagueStructure,
 * GetLeagueParticipantEntrants, …) and keeps the signatures.
 */
readonly class LeagueReader
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueDivisionRepository $leagueDivisionRepository,
        private LeagueGroupRepository $leagueGroupRepository,
        private LeagueWeekRepository $leagueWeekRepository,
        private LeagueWeekRoundRepository $leagueWeekRoundRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
        private LeagueEntrantTicketRepository $leagueEntrantTicketRepository,
        private LeagueRulesResolver $leagueRulesResolver,
        private LeagueHomeAccess $leagueHomeAccess,
    ) {
    }

    /**
     * @throws LeagueNotFound
     */
    public function organiserView(string $leagueId, null|string $viewerPlayerId): LeagueView
    {
        return $this->view($this->leagueRepository->get($leagueId), organiser: true, viewerPlayerId: $viewerPlayerId);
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

        return $this->view($league, organiser: false, viewerPlayerId: $viewerPlayerId);
    }

    private function view(League $league, bool $organiser, null|string $viewerPlayerId): LeagueView
    {
        $leagueWeeks = $this->leagueWeekRepository->ofLeague($league);
        $roundsOfWeek = [];
        $readAsOrganiser = [];

        foreach ($this->leagueWeekRoundRepository->ofLeague($league) as $weekRound) {
            $round = $weekRound->round;
            $competitionId = $round->competition->id->toString();
            $readAsOrganiser[$competitionId] ??= $organiser && $this->leagueHomeAccess->canEditCompetition($viewerPlayerId, $competitionId);
            $roundsOfWeek[$weekRound->week->id->toString()][] = new LeagueViewRound(
                roundId: $round->id->toString(),
                competitionId: $round->competition->id->toString(),
                competitionName: $round->competition->name,
                competitionSlug: $round->competition->slug,
                roundName: $round->name,
                startsAt: $round->startsAt,
                published: $round->areResultsPublished(),
                makeUp: $weekRound->makeUp,
                divisionId: $weekRound->leagueDivision?->id->toString(),
                outsideHome: LeagueRounds::isInHome($league, $round->competition) === false,
                readAsOrganiser: $readAsOrganiser[$competitionId],
            );
        }

        $weeks = array_map(static fn (LeagueWeek $week): LeagueViewWeek => new LeagueViewWeek(
            id: $week->id->toString(),
            position: $week->position,
            label: $week->name,
            startsOn: $week->startsOn,
            counts: $week->counts,
            rounds: $roundsOfWeek[$week->id->toString()] ?? [],
        ), $leagueWeeks);
        $weekInputs = array_map(static fn (LeagueWeek $week): LeagueWeekInput => new LeagueWeekInput(
            id: $week->id->toString(),
            position: $week->position,
            name: $week->name,
            countsAtAll: $week->counts,
            counted: false,
            startsOn: $week->startsOn,
        ), $leagueWeeks);
        $divisions = array_map(static fn (LeagueDivision $division): LeagueDivisionInput => new LeagueDivisionInput($division->id->toString(), $division->name), $this->leagueDivisionRepository->ofLeague($league));
        $groups = array_map(static fn (LeagueGroup $group): LeagueGroupInput => new LeagueGroupInput($group->id->toString(), $group->name), $this->leagueGroupRepository->ofLeague($league));
        $teams = [];
        $entrantInputs = [];
        $removedTeams = [];

        foreach ($this->leagueEntrantRepository->ofLeague($league) as $entrant) {
            $id = $entrant->id->toString();

            if ($entrant->isRemoved()) {
                if ($organiser === false) {
                    continue;
                }

                $removedTeams[] = $id;
            } else {
                $entrantInputs[$id] = self::entrantInput($entrant);
            }

            $teams[$id] = new LeagueViewTeam($id, $entrant->name, $entrant->division?->id->toString(), $entrant->group?->id->toString(), $entrant->isRemoved());
        }

        $tickets = [];

        if ($organiser) {
            foreach ($this->leagueEntrantTicketRepository->ofLeague($league) as $ticket) {
                $tickets[$ticket->entrant->id->toString()][] = $ticket->externalId;
            }
        }

        $rules = $league->rules();
        $result = LeagueCalculator::compute($this->leagueRulesResolver->resolve($rules), new LeagueInput($weekInputs, $divisions, $groups, $entrantInputs, []));

        if ($organiser === false) {
            $result = new LeagueResult($result->tables, $result->groupTables, $result->awards);
        }

        return new LeagueView(
            leagueId: $league->id->toString(),
            name: $league->name,
            slug: $league->slug,
            category: $league->category,
            description: $league->description,
            rules: $rules,
            published: $league->isPublished(),
            home: self::home($league),
            weeks: $weeks,
            divisions: $divisions,
            groups: $groups,
            teams: $teams,
            result: $result,
            unlinked: [],
            removedTeams: $removedTeams,
            tickets: $tickets,
        );
    }

    private static function home(League $league): LeagueHome
    {
        if ($league->series !== null) {
            return new LeagueHome(LeagueHome::SERIES, $league->series->id->toString(), $league->series->name, $league->series->slug, $league->series->organization?->name, $league->series->isPubliclyVisible());
        }

        $organization = $league->organization;
        assert($organization !== null);

        return new LeagueHome(LeagueHome::ORGANIZATION, $organization->id->toString(), $organization->name, $organization->slug, publiclyVisible: $organization->isPubliclyVisible());
    }

    private static function entrantInput(LeagueEntrant $entrant): LeagueEntrantInput
    {
        return new LeagueEntrantInput($entrant->id->toString(), $entrant->name, $entrant->division?->id->toString(), $entrant->group?->id->toString());
    }
}
