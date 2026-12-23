<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Value\League\LeagueCountingWeekDays;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundDay;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * A league as its wizard reads it (GetLeagueWizardState) - the wizard keeps no state of its own: every step reads the
 * league, its home, its divisions, sides and nights (creation-wizard.md "A league").
 */
final readonly class LeagueWizardState
{
    /**
     * @param list<array{id: string, name: string}> $divisions in order
     * @param list<array{id: string, name: string}> $sides in order
     * @param list<LeagueWizardNightState> $nights by week, then event, then start
     * @param list<array{id: string, name: null|string, startsOn: null|DateTimeImmutable, counts: bool, nights: int}> $weeks in order
     */
    public function __construct(
        public string $leagueId,
        public string $name,
        public null|string $description,
        public RoundCategory $category,
        public LeagueRules $rules,
        public bool $published,
        public null|string $seriesId,
        public null|string $organizationId,
        public string $homeName,
        public bool $homeDraft,
        public null|string $homeCountryCode,
        // The weeks that count - an awards night kept as a week is none of them
        public int $weeksCount,
        public array $weeks,
        public int $teamsCount,
        public array $divisions,
        public array $sides,
        public array $nights,
        // false: the stored rules could not be read (shown as the defaults) - never written back from the wizard
        public bool $rulesReadable = true,
    ) {
    }

    /**
     * The same league seen by a viewer who may edit only some of its events (LeagueWizardPages::state())
     *
     * @param list<LeagueWizardNightState> $nights
     */
    public function withNights(array $nights): self
    {
        return new self(
            leagueId: $this->leagueId,
            name: $this->name,
            description: $this->description,
            category: $this->category,
            rules: $this->rules,
            published: $this->published,
            seriesId: $this->seriesId,
            organizationId: $this->organizationId,
            homeName: $this->homeName,
            homeDraft: $this->homeDraft,
            homeCountryCode: $this->homeCountryCode,
            weeksCount: $this->weeksCount,
            weeks: $this->weeks,
            teamsCount: $this->teamsCount,
            divisions: $this->divisions,
            sides: $this->sides,
            nights: $nights,
            rulesReadable: $this->rulesReadable,
        );
    }

    /**
     * Nights of events the viewer may change (the puzzles step and Publish touch only these)
     *
     * @return list<LeagueWizardNightState>
     */
    public function editableNights(): array
    {
        return array_values(array_filter($this->nights, static fn (LeagueWizardNightState $night): bool => $night->editable));
    }

    public function hasNightsManagedBySomeoneElse(): bool
    {
        return count($this->editableNights()) !== count($this->nights);
    }

    /**
     * The weeks without puzzling between two played ones, by their first day
     *
     * @return list<DateTimeImmutable>
     */
    public function skippedWeeks(): array
    {
        $skipped = [];
        $next = null;

        foreach ($this->weeks as $week) {
            if ($week['counts'] === false || $week['startsOn'] === null) {
                continue;
            }

            // Only whole weeks: weeks moved by a few days on the weeks page leave no week out
            while ($next !== null && $next->modify('+6 days') < $week['startsOn'] && count($skipped) < League::MAX_WEEKS) {
                $skipped[] = $next;
                $next = $next->modify('+7 days');
            }

            $next = $week['startsOn']->modify('+7 days');
        }

        return $skipped;
    }

    /**
     * The nights "How many of the N nights count?" counts: the first regular night of each week that counts
     */
    public function countingWeekDays(): LeagueCountingWeekDays
    {
        $nights = [];

        foreach ($this->nights as $night) {
            if ($night->makeUp === false) {
                $nights[] = ['weekId' => $night->weekId, 'day' => RoundTimezone::toLocal($night->startsAt, $night->timezone)];
            }
        }

        return LeagueCountingWeekDays::of($this->weeks, $nights);
    }

    /**
     * The nights that never count and hold no puzzling, named and dated - the awards night
     *
     * @return list<array{name: string, date: DateTimeImmutable}>
     */
    public function awardsNights(): array
    {
        $nights = [];

        foreach ($this->weeks as $week) {
            if ($week['counts'] === false && $week['nights'] === 0 && $week['name'] !== null && $week['startsOn'] !== null) {
                $nights[] = ['name' => $week['name'], 'date' => $week['startsOn']];
            }
        }

        return $nights;
    }

    /**
     * Which places play for each side, in the order of the sides - a night without a place or a side names nothing
     *
     * @return list<array{name: string, places: list<string>}>
     */
    public function placesOfSides(): array
    {
        $places = [];

        foreach ($this->nights as $night) {
            if ($night->sideId !== null && $night->place !== null && $night->makeUp === false) {
                $places[$night->sideId][$night->place] = $night->place;
            }
        }

        return array_map(static fn (array $side): array => ['name' => $side['name'], 'places' => array_values($places[$side['id']] ?? [])], $this->sides);
    }

    public function hasNights(): bool
    {
        return $this->nights !== [];
    }

    /**
     * All groups playing every night in one round: its puzzles are set once, for all of them. A single evening shared by
     * groups that otherwise play apart is not that
     */
    public function groupsShareRounds(): bool
    {
        $groupsOf = [];

        foreach ($this->nights as $night) {
            if ($night->makeUp === false && $night->divisionId !== null) {
                $groupsOf[$night->roundId][$night->divisionId] = true;
            }
        }

        return count($this->divisions) >= 2 && $groupsOf !== [] && array_all($groupsOf, fn (array $groups): bool => count($groups) === count($this->divisions));
    }

    /**
     * The viewer's own nights holding at least one puzzle
     */
    public function nightsWithPuzzles(): int
    {
        return count(array_unique(array_map(
            static fn (LeagueWizardNightState $night): string => $night->roundId,
            array_filter($this->editableNights(), static fn (LeagueWizardNightState $night): bool => $night->puzzleIds !== []),
        )));
    }

    /**
     * How many of the viewer's nights have their puzzle, for each group - nights as events() counts them, a day at a place
     *
     * @return list<array{group: null|string, ready: int, nights: int}> one line without a group's name where there are none
     */
    public function puzzleNights(): array
    {
        $shared = $this->groupsShareRounds();
        $groups = $shared ? [] : array_fill_keys(array_column($this->divisions, 'id'), []);

        foreach ($this->editableNights() as $night) {
            $key = $night->competitionId . '|' . self::dayAtPlace($night);
            $group = $shared ? '' : ($night->divisionId ?? '');
            $groups[$group][$key] = ($groups[$group][$key] ?? true) && $night->puzzleIds !== [];
        }

        $lines = [];

        foreach (array_filter($groups) as $divisionId => $nights) {
            $lines[] = ['group' => $this->divisionName((string) $divisionId), 'ready' => count(array_filter($nights)), 'nights' => count($nights)];
        }

        return $lines;
    }

    /**
     * The events holding the league's nights, in the order of their first night (local days)
     *
     * @return array<string, array{name: string, draft: bool, editable: bool, nights: int, first: DateTimeImmutable, last: DateTimeImmutable}>
     */
    public function events(): array
    {
        $events = [];

        foreach ($this->nights as $night) {
            $local = RoundTimezone::toLocal($night->startsAt, $night->timezone);
            $event = $events[$night->competitionId] ?? ['name' => $night->competitionName, 'draft' => $night->competitionDraft, 'editable' => $night->editable, 'nights' => 0, 'rounds' => [], 'first' => $local, 'last' => $local];
            // A night = a day at a place: the divisions' rounds of one evening are one night, two places are two
            $event['rounds'][self::dayAtPlace($night)] = true;
            $event['nights'] = count($event['rounds']);
            $event['first'] = min($event['first'], $local);
            // A night whose day is not known yet may be on the last day of its week (RoundDay)
            $event['last'] = max($event['last'], $night->dayKnown ? $local : $local->modify(sprintf('+%d days', RoundDay::DAYS_OF_WEEK - 1)));
            $events[$night->competitionId] = $event;
        }

        uasort($events, static fn (array $a, array $b): int => $a['first'] <=> $b['first']);

        return array_map(static fn (array $event): array => [
            'name' => $event['name'],
            'draft' => $event['draft'],
            'editable' => $event['editable'],
            'nights' => $event['nights'],
            'first' => $event['first'],
            'last' => $event['last'],
        ], $events);
    }

    private static function dayAtPlace(LeagueWizardNightState $night): string
    {
        return RoundTimezone::toLocal($night->startsAt, $night->timezone)->format('Y-m-d') . '|' . mb_strtolower(trim((string) $night->place));
    }

    public function divisionName(null|string $divisionId): null|string
    {
        foreach ($this->divisions as $division) {
            if ($division['id'] === $divisionId) {
                return $division['name'];
            }
        }

        return null;
    }
}
