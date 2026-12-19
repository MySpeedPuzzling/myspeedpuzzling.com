<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Results\League\LeagueDivisionInput;
use SpeedPuzzling\Web\Results\League\LeagueEntrantInput;
use SpeedPuzzling\Web\Results\League\LeagueHome;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueRoundCell;
use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Results\League\LeagueViewPerson;
use SpeedPuzzling\Web\Results\League\LeagueViewRound;
use SpeedPuzzling\Web\Results\League\LeagueViewTeam;
use SpeedPuzzling\Web\Results\League\LeagueViewWeek;
use SpeedPuzzling\Web\Results\League\LeagueWeekInput;
use SpeedPuzzling\Web\Services\CompetitionToolkit\StandingCalculator;
use SpeedPuzzling\Web\Services\Leagues\LeagueCalculator;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesResolver;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\StandingEntryInput;
use SpeedPuzzling\Web\Value\StandingRoundInput;

/**
 * A made-up public league built in memory (no database): its rules as stored, divisions, weeks one every 7 days from
 * `$firstDay`, teams with their people and the finished results per week - computed by LeagueCalculator through the
 * real LeagueRulesResolver, as LeagueReader would hand it to the public pages. For template tests of the table part
 * (templates/league/_tables.html.twig) at sizes the fixtures do not have. Made-up names only (public repo).
 */
final class MadeUpLeague
{
    /** @var list<array{string, string, null|string}> id, name, short name */
    private array $divisions = [];

    /** @var array<string, array{name: string, division: null|string, people: list<LeagueViewPerson>}> */
    private array $teams = [];

    /** @var list<array{int, null|string, string, int, bool}> week number, division id, team id, seconds, with a substitute */
    private array $results = [];

    /** @var list<string> divisions without any night */
    private array $withoutNights = [];

    /** @var list<array{int, null|string, string}> make-up nights: week number, division id, day */
    private array $makeUps = [];

    /** @var array<string, bool> a counted week of a division with a night not recorded yet (LeagueInput::weekDivisionKey()) */
    private array $waiting = [];

    /**
     * @param array<string, mixed> $rules as stored in `league.rules`
     */
    public function __construct(
        private readonly array $rules,
        private readonly int $weeks,
        private readonly int $countedWeeks,
        private readonly string $firstDay = '2026-06-06',
        private readonly RoundCategory $category = RoundCategory::Solo,
        private readonly string $name = 'Made-up club championship',
        /** @var array<int, string> the organiser's names of weeks, by number (from 1) */
        private readonly array $weekNames = [],
    ) {
    }

    public function division(string $id, string $name, null|string $short = null): self
    {
        $this->divisions[] = [$id, $name, $short];

        return $this;
    }

    /**
     * @param list<LeagueViewPerson> $people
     */
    public function team(string $id, string $name, null|string $division = null, array $people = []): self
    {
        $this->teams[$id] = ['name' => $name, 'division' => $division, 'people' => $people];

        return $this;
    }

    /**
     * A finished result of `$team` in week `$week` (from 1), played in `$division`.
     */
    public function result(int $week, null|string $division, string $team, int $seconds, bool $withSubstitute = false): self
    {
        $this->results[] = [$week, $division, $team, $seconds, $withSubstitute];

        return $this;
    }

    /**
     * A division that has no night in any week.
     */
    public function divisionWithoutNights(string $id, string $name): self
    {
        $this->withoutNights[] = $id;

        return $this->division($id, $name);
    }

    /**
     * A make-up night for week `$week`, for the teams that missed it.
     */
    public function makeUpNight(int $week, null|string $division, string $day): self
    {
        $this->makeUps[] = [$week, $division, $day];

        return $this;
    }

    /**
     * Week `$week` counts, but a night of it in `$division` is not recorded yet (the organiser's preview).
     */
    public function waiting(int $week, null|string $division): self
    {
        $this->waiting[LeagueInput::weekDivisionKey('w' . $week, $division)] = true;

        return $this;
    }

    public function view(LeagueRulesResolver $resolver): LeagueView
    {
        $rules = LeagueRules::fromArray($this->rules);
        $divisionIds = array_map(static fn (array $division): string => $division[0], $this->divisions);
        $resolved = $resolver->resolve($rules, $divisionIds);
        $divisions = array_map(static fn (array $division): LeagueDivisionInput => new LeagueDivisionInput($division[0], $division[1], $division[2]), $this->divisions);
        $first = new DateTimeImmutable($this->firstDay . ' 18:00', new DateTimeZone('UTC'));
        $weekInputs = [];
        $viewWeeks = [];
        $outsideSeason = [];

        foreach (range(1, $this->weeks) as $number) {
            $id = 'w' . $number;
            $startsAt = $first->modify('+' . (($number - 1) * 7) . ' days');
            $weekInputs[] = new LeagueWeekInput($id, $number, $this->weekNames[$number] ?? null, true, $number <= $this->countedWeeks);
            $rounds = [];

            foreach ($divisionIds !== [] ? $divisionIds : [null] as $divisionId) {
                if ($divisionId !== null && in_array($divisionId, $this->withoutNights, true)) {
                    $outsideSeason[LeagueInput::weekDivisionKey($id, $divisionId)] = true;

                    continue;
                }

                $rounds[] = self::night($id . '-' . ($divisionId ?? 'all'), 'Round ' . $number, $startsAt, $divisionId);
            }

            foreach ($this->makeUps as [$week, $divisionId, $day]) {
                if ($week === $number) {
                    $rounds[] = self::night($id . '-make-up', 'Make-up night', new DateTimeImmutable($day . ' 18:00', new DateTimeZone('UTC')), $divisionId, makeUp: true);
                }
            }

            $viewWeeks[] = new LeagueViewWeek($id, $number, $this->weekNames[$number] ?? null, null, true, $rounds);
        }

        $cells = [];

        foreach ($this->results as [$week, $divisionId, $team, $seconds, $withSubstitute]) {
            $roundId = 'w' . $week . '-' . ($divisionId ?? 'all');
            $entry = new StandingEntryInput('t:' . $team . $roundId, RoundEntryResult::finished($seconds), null, 500, $team);
            $score = StandingCalculator::scoreOf($rules->standingRules(), new StandingRoundInput($roundId, 90, true, []), $entry);
            $cells[] = new LeagueRoundCell('w' . $week, $roundId, $divisionId, $team, $score, withSubstitute: $withSubstitute, piecesCount: 500, entryRef: 'team:' . $team . '-' . $roundId);
        }

        $entrants = [];
        $teams = [];

        foreach ($this->teams as $id => $team) {
            $entrants[$id] = new LeagueEntrantInput($id, $team['name'], $team['division'], null);
            $teams[$id] = new LeagueViewTeam($id, $team['name'], $team['division'], null, people: $team['people']);
        }

        $result = LeagueCalculator::compute($resolved, new LeagueInput($weekInputs, $divisions, [], $entrants, $cells, countedByWeekDivision: array_map(static fn (): bool => false, $outsideSeason), waitingByWeekDivision: $this->waiting, outsideSeasonByWeekDivision: $outsideSeason));

        return new LeagueView(
            leagueId: '018d0060-0000-0000-0000-00000000aaaa',
            name: $this->name,
            slug: 'made-up-club-championship',
            category: $this->category,
            description: null,
            rules: $rules,
            published: true,
            home: new LeagueHome(LeagueHome::SERIES, 'home', 'Made-up puzzle club', 'made-up-puzzle-club'),
            weeks: $viewWeeks,
            divisions: $divisions,
            groups: [],
            teams: $teams,
            result: $result,
        );
    }

    private static function night(string $roundId, string $name, DateTimeImmutable $startsAt, null|string $divisionId, bool $makeUp = false): LeagueViewRound
    {
        return new LeagueViewRound(
            roundId: $roundId,
            competitionId: 'event',
            competitionName: 'Club nights',
            competitionSlug: 'club-nights',
            roundName: $name,
            startsAt: $startsAt,
            published: true,
            makeUp: $makeUp,
            divisionId: $divisionId,
            divisionIds: [$divisionId],
            timezone: 'UTC',
        );
    }
}
