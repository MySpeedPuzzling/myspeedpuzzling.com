<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\PuzzlePlan;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Query\GetLeagueStructure;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlan;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanTeam;
use SpeedPuzzling\Web\Results\League\LeagueTeamPuzzle;
use SpeedPuzzling\Web\Value\League\LeaguePlanGap;
use SpeedPuzzling\Web\Value\League\LeaguePlanVisibility;
use SpeedPuzzling\Web\Value\League\LeaguePuzzlePlanCellState;
use SpeedPuzzling\Web\Value\RoundDay;
use SpeedPuzzling\Web\Value\RoundTimezone;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The one puzzle of the plan a team's own players see now (docs/features/leagues/puzzle-plan.md "Who sees the plan"). Pure,
 * over one read of the plan; every doubt is answered with nothing.
 *
 * - The team's nights are the plan's places; in a week a make-up night stands for, the make-up it is entered in counts
 *   instead, with the puzzle it missed (MissedNightPuzzles).
 * - A night begins at the round's start, or with its stopwatch when that was started earlier. Only the day is known: with
 *   the stopwatch, else once the day is over at the venue - never at the made-up noon.
 * - "When their night starts": the last night that began, until the team has its result (or did not come).
 *   "Before the night": that night while its day lasts, then the next one - one night, never the season.
 * - Nothing from an event that is not public, and no puzzle the site still keeps secret anywhere (a night that hides it,
 *   its site-wide date).
 *
 * @phpstan-import-type LeagueStructureRound from GetLeagueStructure
 * @phpstan-type TeamNight array{weekId: string, round: LeagueStructureRound, puzzleId: null|string, done: bool}
 */
#[Exclude]
final class TeamPuzzlesNow
{
    // Where a day ends last - for a night whose place nobody knows
    private const string LAST_ZONE = 'Etc/GMT+12';

    /** @var array<string, LeagueStructureRound> */
    private array $rounds = [];
    /** @var array<string, array{position: int, name: null|string}> */
    private array $weeks = [];
    /** @var array<string, LeaguePuzzlePlanTeam> */
    private array $teams = [];
    /** @var array<string, true> */
    private array $secret = [];
    /** @var array<string, true> */
    private array $pictureHidden = [];
    private readonly MissedNightPuzzles $makeUps;

    /**
     * @param LeaguePuzzlePlan $plan read with everything in it (a trusted reader) - a night whose results are not public
     *                               yet still says which night a team plays
     */
    public function __construct(
        private readonly LeaguePuzzlePlanSource $source,
        LeaguePuzzlePlan $plan,
        private readonly LeaguePlanVisibility $visibility,
        private readonly DateTimeImmutable $now,
    ) {
        foreach ($plan->teams as $team) {
            $this->teams[$team->id] = $team;
        }

        foreach ($source->structure['weeks'] as $week) {
            $this->weeks[strtolower($week['id'])] = ['position' => $week['position'], 'name' => $week['name']];
        }

        $divisionIds = array_map(static fn (array $division): string => strtolower($division['id']), $source->structure['divisions']);
        $nights = [];
        $roundPuzzles = [];
        $onPublicNight = [];

        foreach ($source->structure['rounds'] as $round) {
            $roundId = strtolower($round['round_id']);
            $this->rounds[$roundId] ??= $round;

            foreach ($round['division_id'] !== null ? [strtolower($round['division_id'])] : ($divisionIds !== [] ? $divisionIds : [null]) as $divisionId) {
                $nights[] = ['roundId' => $roundId, 'weekId' => strtolower($round['week_id']), 'divisionId' => $divisionId, 'makeUp' => $round['make_up']];
            }

            foreach ($round['puzzles'] as $puzzle) {
                $roundPuzzles[$roundId][$puzzle['puzzle_id']] = $puzzle['round_puzzle_id'];
                $onPublicNight[$puzzle['puzzle_id']] = ($onPublicNight[$puzzle['puzzle_id']] ?? false) || $round['public'];

                if ($puzzle['hidden']) {
                    $this->secret[$puzzle['puzzle_id']] = true;
                }

                if ($puzzle['image_hidden']) {
                    $this->pictureHidden[$puzzle['puzzle_id']] = true;
                }
            }
        }

        foreach ($onPublicNight as $puzzleId => $public) {
            if ($public === false) {
                $this->secret[$puzzleId] = true;
            }
        }

        foreach ($source->stored['puzzles'] as $puzzleId => $puzzle) {
            if ($puzzle['hidden']) {
                $this->secret[$puzzleId] = true;
            }
        }

        $this->makeUps = new MissedNightPuzzles([
            'nights' => $nights,
            'planned' => array_map(static fn (array $planned): string => $planned['puzzleId'], $source->stored['planned']),
            'roundPuzzles' => $roundPuzzles,
        ], $source->entries, $source->identity, $source->teams);
    }

    public function ofTeam(string $teamId): null|LeagueTeamPuzzle
    {
        $team = $this->teams[$teamId] ?? null;
        $night = $team !== null ? $this->nightToShow($this->nightsOf($team)) : null;
        $puzzleId = $night['puzzleId'] ?? null;
        $puzzle = $puzzleId !== null ? $this->source->stored['puzzles'][$puzzleId] ?? null : null;

        if ($team === null || $night === null || $puzzleId === null || $puzzle === null || $night['round']['public'] === false || isset($this->secret[$puzzleId])) {
            return null;
        }

        $week = $this->weeks[$night['weekId']] ?? null;

        if ($week === null) {
            return null;
        }

        $pictureHidden = isset($this->pictureHidden[$puzzleId]);

        return new LeagueTeamPuzzle(
            teamId: $teamId,
            teamName: $team->name,
            weekPosition: $week['position'],
            weekName: $week['name'],
            localStart: RoundTimezone::toLocal($night['round']['starts_at'], $night['round']['timezone']),
            timeKnown: $night['round']['time_known'],
            dayKnown: $night['round']['day_known'],
            place: $night['round']['place'],
            puzzleId: $puzzleId,
            puzzleName: $puzzle['name'],
            pieces: $puzzle['pieces'],
            brand: $puzzle['brand'],
            image: $pictureHidden ? null : $puzzle['image'],
            imageHidden: $pictureHidden,
        );
    }

    /**
     * Why the teams that see nothing see nothing - every other team has a player who can see its puzzle on the page now.
     *
     * @return array<value-of<LeaguePlanGap>, int> reason => teams, in the enum's order
     */
    public function gaps(): array
    {
        $gaps = [];

        foreach ($this->teams as $team) {
            $gap = $this->gapOf($team);

            if ($gap !== null) {
                $gaps[$gap->value] = ($gaps[$gap->value] ?? 0) + 1;
            }
        }

        return array_filter(array_replace(array_fill_keys(array_column(LeaguePlanGap::cases(), 'value'), 0), $gaps));
    }

    private function gapOf(LeaguePuzzlePlanTeam $team): null|LeaguePlanGap
    {
        if ($this->source->identity->hasConfirmedPlayer($team->id) === false) {
            return $this->source->identity->playersOfTeam($team->id) === [] ? LeaguePlanGap::NoPlayer : LeaguePlanGap::ToConfirm;
        }

        if ($this->ofTeam($team->id) !== null) {
            return null;
        }

        $nights = $this->nightsOf($team);
        $night = $this->nightToShow($nights);

        if ($night !== null) {
            return $night['puzzleId'] === null ? LeaguePlanGap::NotPlanned : LeaguePlanGap::Secret;
        }

        return match (true) {
            $nights === [] => LeaguePlanGap::NotPlanned,
            array_any($nights, fn (array $night): bool => $night['done'] === false && $this->hasBegun($night['round']) === false) => LeaguePlanGap::NotStarted,
            default => LeaguePlanGap::Over,
        };
    }

    /**
     * @return list<TeamNight> in the order they are played
     */
    private function nightsOf(LeaguePuzzlePlanTeam $team): array
    {
        $nights = [];
        $madeUp = [];

        foreach ($this->makeUps->nightsOf($team->id) as $night) {
            $nights[] = ['weekId' => $night['weekId'], 'round' => $this->rounds[$night['roundId']], 'puzzleId' => $night['puzzleId'], 'done' => $night['played']];
            $madeUp += array_fill_keys($night['standsFor'], true);
        }

        foreach ($team->cells as $weekId => $cell) {
            if (isset($madeUp[$weekId]) === false) {
                $nights[] = [
                    'weekId' => (string) $weekId,
                    'round' => $this->rounds[$cell->roundId],
                    'puzzleId' => $cell->puzzleId,
                    'done' => $cell->state === LeaguePuzzlePlanCellState::Played || $cell->state === LeaguePuzzlePlanCellState::Missed,
                ];
            }
        }

        usort($nights, fn (array $one, array $other): int => [$one['round']['starts_at'], $this->weeks[$one['weekId']]['position'] ?? 0] <=> [$other['round']['starts_at'], $this->weeks[$other['weekId']]['position'] ?? 0]);

        return $nights;
    }

    /**
     * @param list<TeamNight> $nights
     * @return null|TeamNight
     */
    private function nightToShow(array $nights): null|array
    {
        if ($this->visibility === LeaguePlanVisibility::Organisers) {
            return null;
        }

        $last = array_last(array_filter($nights, fn (array $night): bool => $this->hasBegun($night['round'])));
        $next = $this->visibility === LeaguePlanVisibility::BeforeNight
            ? array_find($nights, fn (array $night): bool => $night['done'] === false && $this->hasBegun($night['round']) === false)
            : null;

        if ($last !== null && $last['done'] === false && ($next === null || $this->dayEnd($last['round']) > $this->now)) {
            return $last;
        }

        return $next;
    }

    /**
     * @param LeagueStructureRound $round
     */
    private function hasBegun(array $round): bool
    {
        // A start set for later is a stopwatch that has not started
        return ($round['stopwatch_started_at'] !== null && $round['stopwatch_started_at'] <= $this->now)
            || ($round['time_known'] ? RoundDay::latestStart($round['starts_at'], $round['day_known']) : $this->dayEnd($round)) <= $this->now;
    }

    /**
     * @param LeagueStructureRound $round
     */
    private function dayEnd(array $round): DateTimeImmutable
    {
        // A day not known yet: the end of the last day of its week (RoundDay)
        $day = RoundTimezone::toLocal(RoundDay::latestStart($round['starts_at'], $round['day_known']), $round['timezone'])->format('Y-m-d');

        return new DateTimeImmutable($day, new DateTimeZone($round['timezone_assumed'] ? self::LAST_ZONE : $round['timezone']))->modify('+1 day');
    }
}
