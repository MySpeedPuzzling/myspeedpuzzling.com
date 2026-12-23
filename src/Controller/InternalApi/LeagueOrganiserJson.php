<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Results\League\LeagueAwardEntry;
use SpeedPuzzling\Web\Results\League\LeagueAwardLine;
use SpeedPuzzling\Web\Results\League\LeagueDivisionInput;
use SpeedPuzzling\Web\Results\League\LeagueGroupInput;
use SpeedPuzzling\Web\Results\League\LeagueGroupRow;
use SpeedPuzzling\Web\Results\League\LeagueGroupTable;
use SpeedPuzzling\Web\Results\League\LeaguePart;
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Results\League\LeagueUnlinkedEntry;
use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Results\League\LeagueViewPerson;
use SpeedPuzzling\Web\Results\League\LeagueViewRound;
use SpeedPuzzling\Web\Results\League\LeagueViewTeam;
use SpeedPuzzling\Web\Results\League\LeagueViewWeek;
use SpeedPuzzling\Web\Results\League\LeagueWarning;
use SpeedPuzzling\Web\Results\League\LeagueWeekCell;
use SpeedPuzzling\Web\Services\Api\LeagueValueText;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;

/**
 * The organiser view of a league as the internal API answers it (`GET /internal-api/leagues/{id}/standings`) -
 * LeagueReader::organiserView(id, null) whole: everything the organiser's preview shows, with ids, tickets, warnings,
 * entries not in the league yet and the puzzle of each cell (organiser only - never in a public output). Every number
 * comes with its table's `format` (LeagueValueFormat) and as `…Text` formatted generically.
 */
final class LeagueOrganiserJson
{
    /**
     * @return array<string, mixed>
     */
    public static function of(LeagueView $view): array
    {
        $table = static fn (LeagueTable $table): array => [
            'divisionId' => $table->divisionId,
            'format' => $table->format->value,
            'provisional' => $table->provisional,
            'weeksCounted' => $table->weeksCounted,
            'weeksCounting' => $table->weeksCounting,
            'rows' => array_map(static fn (LeagueRow $row): array => [
                'entrantId' => $row->entrantId,
                'rank' => $row->rank,
                'complete' => $row->complete,
                'total' => $row->total,
                'totalText' => LeagueValueText::of($row->total, $table->format),
                'played' => $row->played,
                'kept' => $row->kept,
                'cells' => array_map(static fn (string $weekId, LeagueWeekCell $cell): array => [
                    'weekId' => $weekId,
                    'status' => $cell->status->value,
                    'value' => $cell->value,
                    'valueText' => LeagueValueText::of($cell->value, $table->format),
                    'dropped' => $cell->dropped,
                    'playedTwice' => $cell->playedTwice,
                    'withSubstitute' => $cell->withSubstitute,
                    'oneMissing' => $cell->oneMissing,
                    'roundId' => $cell->roundId,
                    'puzzleId' => $cell->puzzleId,
                    'makeUpForWeekId' => $cell->makeUpForWeekId,
                ] + ($cell->divisionId !== null ? ['divisionId' => $cell->divisionId] : []), array_map(strval(...), array_keys($row->cells)), array_values($row->cells)),
            ], $table->rows),
        ];

        $json = [
            'league' => [
                'id' => $view->leagueId,
                'name' => $view->name,
                'slug' => $view->slug,
                'category' => $view->category->value,
                'description' => $view->description,
                'published' => $view->published,
                'home' => [
                    'kind' => $view->home->kind,
                    'id' => $view->home->id,
                    'name' => $view->home->name,
                    'slug' => $view->home->slug,
                    'organizationName' => $view->home->organizationName,
                    'publiclyVisible' => $view->home->publiclyVisible,
                ],
                'rules' => LeagueApiReader::rules($view->rules),
            ],
            'divisions' => array_map(static fn (LeagueDivisionInput $division): array => ['id' => $division->id, 'name' => $division->name, 'shortName' => $division->shortName], $view->divisions),
            'groups' => array_map(static fn (LeagueGroupInput $group): array => ['id' => $group->id, 'name' => $group->name], $view->groups),
            'weeks' => array_map(static fn (LeagueViewWeek $week): array => [
                'id' => $week->id,
                'position' => $week->position,
                'label' => $week->label,
                'startsOn' => $week->startsOn?->format('Y-m-d'),
                'counts' => $week->counts,
                'rounds' => array_map(static fn (LeagueViewRound $round): array => [
                    'roundId' => $round->roundId,
                    'roundName' => $round->roundName,
                    'competitionId' => $round->competitionId,
                    'competitionName' => $round->competitionName,
                    'startsAt' => $round->startsAt->format(DATE_ATOM),
                    // false = played on one of the 7 days from startsAt, which one is not known yet (RoundDay)
                    'dayKnown' => $round->dayKnown,
                    'published' => $round->published,
                    'recorded' => $round->recorded,
                    'makeUp' => $round->makeUp,
                    'divisionIds' => $round->divisionIds !== [] ? $round->divisionIds : [$round->divisionId],
                    'outsideHome' => $round->outsideHome,
                    'readAsOrganiser' => $round->readAsOrganiser,
                    'place' => $round->place,
                    'sideId' => $round->sideId,
                ], $week->rounds),
            ], $view->weeks),
            'teams' => array_values(array_map(static fn (LeagueViewTeam $team): array => [
                'id' => $team->id,
                'name' => $team->name,
                'divisionId' => $team->divisionId,
                'groupId' => $team->groupId,
                'removed' => $team->removed,
                'tickets' => $view->tickets[$team->id] ?? [],
                'people' => array_map(static fn (LeagueViewPerson $person): array => [
                    'name' => $person->name,
                    'country' => $person->country,
                    'playerCode' => $person->linkProfile ? $person->playerCode : null,
                ], $team->people),
            ], $view->teams)),
            'tables' => array_map($table, $view->result->tables),
            'sideTables' => array_map(static fn (LeagueGroupTable $table): array => [
                'divisionId' => $table->divisionId,
                'format' => $table->format->value,
                'k' => $table->k,
                'rows' => array_map(static fn (LeagueGroupRow $row): array => [
                    'groupId' => $row->groupId,
                    'rank' => $row->rank,
                    'total' => $row->total,
                    'totalText' => LeagueValueText::of($row->total, $table->format),
                    'weeks' => array_map(
                        static fn (string $weekId, null|int $value): array => ['weekId' => $weekId, 'value' => $value],
                        array_map(strval(...), array_keys($row->weeks)),
                        array_values($row->weeks),
                    ),
                ], $table->rows),
                'topBySide' => $table->topBySide,
            ], $view->result->groupTables),
            'awards' => array_map(static fn (LeagueAwardLine $line): array => [
                'key' => $line->key,
                'divisionId' => $line->divisionId,
                'format' => $line->format->value,
                'entries' => array_map(static fn (LeagueAwardEntry $entry): array => [
                    'entrantId' => $entry->entrantId,
                    'value' => $entry->value,
                    'valueText' => LeagueValueText::of($entry->value, $line->format),
                ], $line->entries),
            ], $view->result->awards),
            'warnings' => array_map(static fn (LeagueWarning $warning): array => array_filter([
                'kind' => $warning->kind->value,
                'weekId' => $warning->weekId,
                'entrantId' => $warning->entrantId,
                'roundId' => $warning->roundId,
                'participantIds' => $warning->participantIds,
                'family' => $warning->family,
                'param' => $warning->param,
            ], static fn (mixed $value): bool => $value !== null && $value !== []), $view->result->warnings),
            'unlinked' => array_map(static fn (LeagueUnlinkedEntry $entry): array => [
                'weekId' => $entry->weekId,
                'roundId' => $entry->roundId,
                'entry' => $entry->entryRef,
                'names' => $entry->names,
                'suggestions' => $entry->suggestions,
            ], $view->unlinked),
            'removedTeams' => $view->removedTeams,
        ];

        // A league shown in parts (side-tables.md): the parts `?table=` takes, and the one this answer is of (null = the
        // whole league)
        if ($view->parts !== []) {
            $json['part'] = $view->part?->key;
            $json['parts'] = array_map(static fn (LeaguePart $part): array => ['key' => $part->key, 'kind' => $part->kind->value, 'name' => $part->name], $view->parts);
        }

        // The overall table (moving-divisions.md Part 3) - only when the league has one
        $overall = $view->result->overall;

        if ($overall !== null) {
            $json['overall'] = [
                'name' => $overall->name,
                'position' => $overall->first ? 'first' : 'last',
                'marks' => $overall->marks,
            ] + array_diff_key($table($overall->table), ['divisionId' => true]);
        }

        return $json;
    }
}
