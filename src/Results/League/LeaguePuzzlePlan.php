<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\League\LeaguePuzzlePlanProblemKind;

/**
 * A league's puzzle plan as LeaguePuzzlePlanReader reads it for the organiser (docs/features/leagues/puzzle-plan.md):
 * the sets, the nights, every team with its places, how many copies each night uses and what does not fit. Organisers
 * only - nothing public is ever built from it.
 */
final readonly class LeaguePuzzlePlan
{
    /**
     * @param 'solo'|'duo'|'team' $category
     * @param array<string, string> $divisions id => name, in order
     * @param array<string, array{position: int, name: null|string, startsOn: null|DateTimeImmutable}> $weeks by id, in order
     * @param array<string, LeaguePuzzlePlanSet> $sets by setKey() - the mode in use
     * @param array<string, LeaguePuzzlePlanSet> $otherSets the same puzzles the other way (one set / a set per division), [] without divisions
     * @param array<string, LeaguePuzzlePlanNight> $nights by round id, in the season's order (no make-up nights)
     * @param list<LeaguePuzzlePlanTeam> $teams by division, evening, name
     * @param array<string, array<string, int>> $used "tables key|set key" => puzzle id => copies in use
     * @param list<LeaguePuzzlePlanIssue> $issues
     * @param array<string, list<string>> $nightsToPrepare round id => planned puzzles it does not hold; an empty list = only its format is missing
     */
    public function __construct(
        public string $leagueId,
        public string $name,
        public string $category,
        public array $divisions,
        public array $weeks,
        public bool $wholeLeague,
        // Saved, or only proposed from the puzzles on the nights
        public bool $setsSaved,
        public array $sets,
        public array $otherSets,
        public array $nights,
        public array $teams,
        public array $used = [],
        public array $issues = [],
        public array $nightsToPrepare = [],
        // In no table and in no row of the plan: the league has divisions and they have none
        public int $teamsWithoutDivision = 0,
    ) {
    }

    public function setKey(null|string $divisionId): string
    {
        return $this->wholeLeague ? '' : (string) $divisionId;
    }

    public function setOf(LeaguePuzzlePlanTeam $team): LeaguePuzzlePlanSet
    {
        return $this->sets[$this->setKey($team->divisionId)] ?? new LeaguePuzzlePlanSet($team->divisionId, null, [], []);
    }

    /**
     * Copies of a puzzle in use on a night by the teams that share the set.
     */
    public function used(LeaguePuzzlePlanNight $night, string $setKey, string $puzzleId): int
    {
        return $this->used[$night->tablesKey . '|' . $setKey][$puzzleId] ?? 0;
    }

    /**
     * Something is planned - not only recorded.
     */
    public function isPlanned(): bool
    {
        return array_any($this->teams, static fn (LeaguePuzzlePlanTeam $team): bool => array_any($team->cells, static fn (LeaguePuzzlePlanCell $cell): bool => $cell->puzzleId !== null && $cell->state->isFact() === false));
    }

    public function openCells(): int
    {
        return $this->count(static fn (LeaguePuzzlePlanCell $cell): bool => $cell->isOpen() && $cell->state->isOnTheNight());
    }

    /**
     * Whether filling the empty places would place anybody: a puzzle the team has not had, with a copy to spare that
     * night. False = only other numbers of copies or a shuffle can help.
     */
    public function canFill(): bool
    {
        foreach ($this->teams as $team) {
            $had = [...$team->alsoHad, ...array_filter(array_map(static fn (LeaguePuzzlePlanCell $cell): null|string => $cell->puzzleId, $team->cells))];

            foreach ($team->cells as $cell) {
                if ($cell->isOpen() === false || $cell->state->isOnTheNight() === false) {
                    continue;
                }

                foreach ($this->setOf($team)->puzzles as $puzzle) {
                    if (in_array($puzzle->id, $had, true) === false && $this->used($this->nights[$cell->roundId], $this->setKey($team->divisionId), $puzzle->id) < $puzzle->copies) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    public function conflictCells(): int
    {
        return $this->count(static fn (LeaguePuzzlePlanCell $cell): bool => $cell->conflicts !== []);
    }

    /**
     * The issues as the page lists them: the same gap on several nights is one line.
     *
     * @return list<LeaguePuzzlePlanIssue>
     */
    public function groupedIssues(): array
    {
        $grouped = [];

        foreach ($this->issues as $index => $issue) {
            $sameGap = $issue->kind === LeaguePuzzlePlanProblemKind::NightShort;
            $key = $sameGap ? implode('|', [$issue->kind->value, $issue->divisionId, $issue->evening, $issue->needed, $issue->available, $issue->without]) : (string) $index;
            $grouped[$key] = isset($grouped[$key]) ? $grouped[$key]->inWeeksToo($issue->weekIds) : $issue;
        }

        return array_values($grouped);
    }

    /**
     * Weeks for a sentence: three or more in a row without names of their own are one span ("Week 1-6").
     *
     * @param list<string> $weekIds
     *
     * @return list<array{name: null|string, position: string}>
     */
    public function weekLabels(array $weekIds): array
    {
        $spans = [];

        foreach ($weekIds as $weekId) {
            $week = $this->weeks[$weekId] ?? null;

            if ($week === null) {
                continue;
            }

            $last = array_key_last($spans);

            if ($week['name'] === null && $last !== null && $spans[$last]['name'] === null && $spans[$last]['to'] === $week['position'] - 1) {
                $spans[$last]['to'] = $week['position'];
            } else {
                $spans[] = ['name' => $week['name'], 'from' => $week['position'], 'to' => $week['position']];
            }
        }

        $labels = [];

        foreach ($spans as $span) {
            if ($span['to'] - $span['from'] > 1) {
                $labels[] = ['name' => null, 'position' => $span['from'] . '-' . $span['to']];

                continue;
            }

            for ($position = $span['from']; $position <= $span['to']; $position++) {
                $labels[] = ['name' => $span['name'], 'position' => (string) $position];
            }
        }

        return $labels;
    }

    /**
     * The teams as the page shows them: one block per division and evening.
     *
     * @return list<array{divisionId: null|string, evening: string, setKey: string, teams: list<LeaguePuzzlePlanTeam>, nights: array<string, list<LeaguePuzzlePlanNight>>}> nights by week id
     */
    public function blocks(): array
    {
        $blocks = [];

        foreach ($this->teams as $team) {
            $key = $team->divisionId . '|' . $team->evening;
            $blocks[$key] ??= ['divisionId' => $team->divisionId, 'evening' => $team->evening, 'setKey' => $this->setKey($team->divisionId), 'teams' => [], 'nights' => []];
            $blocks[$key]['teams'][] = $team;

            foreach ($team->cells as $weekId => $cell) {
                $night = $this->nights[$cell->roundId];
                $blocks[$key]['nights'][$weekId][$night->tablesKey] ??= $night;
            }
        }

        return array_values(array_map(static function (array $block): array {
            $block['nights'] = array_map(array_values(...), $block['nights']);

            return $block;
        }, $blocks));
    }

    /**
     * The puzzle a page or the API names by its key - never by the id of a secret one.
     */
    public function puzzleIdByKey(string $key): null|string
    {
        foreach ([...array_values($this->sets), ...array_values($this->otherSets)] as $set) {
            foreach ([...$set->puzzles, ...$set->others] as $puzzle) {
                if ($puzzle->key === strtolower($key)) {
                    return $puzzle->id;
                }
            }
        }

        return null;
    }

    /**
     * @param callable(LeaguePuzzlePlanCell): bool $matches
     */
    private function count(callable $matches): int
    {
        $count = 0;

        foreach ($this->teams as $team) {
            $count += count(array_filter($team->cells, $matches));
        }

        return $count;
    }
}
