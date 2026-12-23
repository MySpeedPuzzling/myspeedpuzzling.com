<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * The guest JSON of a league (plan CORE "Guest JSON", §3.4) - a whitelist of a public LeagueView (publicView(asGuest:
 * true)): no id but the league's, no participant or external ids, tickets, links or overrides, and never a cell's
 * puzzle. Teams, sides and divisions are named, weeks are their positions. PUB adds the page URL and `generatedAtMs`.
 */
final class LeaguePublicJson
{
    /**
     * @return array<string, mixed>
     */
    public static function of(LeagueView $view): array
    {
        $divisionNames = [];

        foreach ($view->divisions as $division) {
            $divisionNames[$division->id] = $division->name;
        }

        $sideNames = [];

        foreach ($view->groups as $group) {
            $sideNames[$group->id] = $group->name;
        }

        $weekPositions = [];

        foreach ($view->weeks as $week) {
            $weekPositions[$week->id] = $week->position;
        }

        $teamName = static fn (string $entrantId): string => $view->teams[$entrantId]->name ?? '';
        $table = static fn (LeagueTable $table): array => [
            'division' => $table->divisionId !== null ? $divisionNames[$table->divisionId] ?? null : null,
            'provisional' => $table->provisional,
            'weeksCounted' => $table->weeksCounted,
            'weeksCounting' => $table->weeksCounting,
            'format' => $table->format->value,
            'rows' => array_map(static fn (LeagueRow $row): array => [
                'rank' => $row->rank,
                'complete' => $row->complete,
                'name' => $teamName($row->entrantId),
                'side' => ($side = $view->teams[$row->entrantId]->groupId ?? null) !== null ? $sideNames[$side] ?? null : null,
                'people' => array_map(static fn (LeagueViewPerson $person): array => [
                    'name' => $person->name,
                    'country' => $person->country,
                    'playerCode' => $person->linkProfile ? $person->playerCode : null,
                ], $view->teams[$row->entrantId]->people ?? []),
                'total' => $row->total,
                'played' => $row->played,
                'kept' => $row->kept,
                'cells' => self::cells($row, $weekPositions, $divisionNames),
            ], $table->rows),
        ];

        $json = [
            'league' => [
                'id' => $view->leagueId,
                'name' => $view->name,
                'category' => $view->category->value,
                'description' => $view->description,
                'home' => ['kind' => $view->home->kind, 'name' => $view->home->name, 'organizationName' => $view->home->organizationName],
                'rules' => $view->rules->toArray(),
            ],
            'weeks' => array_map(static fn (LeagueViewWeek $week): array => [
                'position' => $week->position,
                'label' => $week->label,
                'startsOn' => $week->startsOn?->format('Y-m-d'),
                'counts' => $week->counts,
            ], $view->weeks),
            'tables' => array_map($table, $view->result->tables),
            'sideTables' => array_map(static fn (LeagueGroupTable $table): array => [
                'division' => $table->divisionId !== null ? $divisionNames[$table->divisionId] ?? null : null,
                'k' => $table->k,
                'format' => $table->format->value,
                'rows' => array_map(static fn (LeagueGroupRow $row): array => [
                    'name' => $sideNames[$row->groupId] ?? '',
                    'rank' => $row->rank,
                    'total' => $row->total,
                    'weeks' => self::sideWeeks($row, $weekPositions),
                ], $table->rows),
                'topBySide' => array_map(
                    static fn (string $sideId, array $entrantIds): array => ['side' => $sideNames[$sideId] ?? '', 'teams' => array_map($teamName, $entrantIds)],
                    array_keys($table->topBySide),
                    $table->topBySide,
                ),
            ], $view->result->groupTables),
            'awards' => array_map(static fn (LeagueAwardLine $line): array => [
                'key' => $line->key,
                'division' => $line->divisionId !== null ? $divisionNames[$line->divisionId] ?? null : null,
                'format' => $line->format->value,
                'entries' => array_map(static fn (LeagueAwardEntry $entry): array => ['name' => $teamName($entry->entrantId), 'value' => $entry->value], $line->entries),
            ], $view->result->awards),
        ];

        // A league shown in parts (side-tables.md): which one this answer is of (`?table=`) and the others
        if ($view->part !== null) {
            $json['part'] = $view->part->key;
            $json['parts'] = array_map(static fn (LeaguePart $part): array => ['key' => $part->key, 'kind' => $part->kind->value, 'name' => $part->name], $view->parts);
        }

        if ($view->weekRanking !== null) {
            $json['roundRanking'] = [
                'week' => $view->weekRanking->position,
                'rankedByPuzzle' => $view->weekRanking->placedByPuzzle,
                'rows' => array_map(static fn (LeagueWeekRankingRow $row): array => [
                    'rank' => $row->rank,
                    'name' => $teamName($row->entrantId),
                    'side' => ($side = $view->teams[$row->entrantId]->groupId ?? null) !== null ? $sideNames[$side] ?? null : null,
                    'result' => $row->result?->toWire(),
                    'value' => $row->value,
                ], $view->weekRanking->rows),
            ];
        }

        // The overall table (moving-divisions.md Part 3) - only when the league has one: `name` null = "Overall" in the
        // reader's language, each cell's `division` = where it was earned
        $overall = $view->result->overall;

        if ($overall !== null) {
            $json['overall'] = [
                'name' => $overall->name,
                'position' => $overall->first ? 'first' : 'last',
                'marks' => $overall->marks,
            ] + array_diff_key($table($overall->table), ['division' => true]);
        }

        return $json;
    }

    /**
     * `division` (the name of the division the week was played in - divisions from the event, moving-divisions.md Part 1)
     * only on a cell of another division than its table's: a `played_elsewhere` cell, a `now_all` value.
     *
     * @param array<string, int> $weekPositions
     * @param array<string, string> $divisionNames
     * @return list<array{week: int, status: string, value: null|int, dropped: bool, playedTwice: bool, withSubstitute: bool, oneMissing: bool, makeUp: bool, division?: null|string}>
     */
    private static function cells(LeagueRow $row, array $weekPositions, array $divisionNames): array
    {
        $cells = [];

        foreach ($row->cells as $weekId => $cell) {
            $one = [
                'week' => $weekPositions[(string) $weekId] ?? 0,
                'status' => $cell->status->value,
                'value' => $cell->value,
                'dropped' => $cell->dropped,
                'playedTwice' => $cell->playedTwice,
                'withSubstitute' => $cell->withSubstitute,
                'oneMissing' => $cell->oneMissing,
                'makeUp' => $cell->makeUpForWeekId !== null,
            ];

            if ($cell->divisionId !== null) {
                $one['division'] = $divisionNames[$cell->divisionId] ?? null;
            }

            $cells[] = $one;
        }

        return $cells;
    }

    /**
     * @param array<string, int> $weekPositions
     * @return list<array{week: int, value: null|int}>
     */
    private static function sideWeeks(LeagueGroupRow $row, array $weekPositions): array
    {
        $weeks = [];

        foreach ($row->weeks as $weekId => $value) {
            $weeks[] = ['week' => $weekPositions[(string) $weekId] ?? 0, 'value' => $value];
        }

        return $weeks;
    }
}
