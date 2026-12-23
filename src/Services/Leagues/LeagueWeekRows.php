<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Entity\LeagueGroup;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueNight;
use SpeedPuzzling\Web\Value\League\LeaguePlaceName;
use SpeedPuzzling\Web\Value\League\LeagueSeasonWord;

/**
 * The weeks page's weeks as it shows them: a night serving several divisions the same way is one row, and after a
 * refused save what differs from the saved season is `open` - the organiser lands at what was typed - and a night that is
 * not in the league yet is not `saved`.
 *
 * @phpstan-type PostedRound array{roundId: string, divisionId: null|string, makeUp: bool, place: string, sideId: null|string}
 * @phpstan-type PostedWeek array{id: string, name: string, startsOn: string, counts: bool, rounds: list<PostedRound>}
 * @phpstan-type WeekNight array{roundId: string, divisionIds: list<string>, makeUp: bool, place: string, sideId: null|string, open: bool, saved: bool, anchor: string}
 * @phpstan-type PageWeek array{id: string, name: string, startsOn: string, counts: bool, open: bool, nights: list<WeekNight>}
 */
final class LeagueWeekRows
{
    /**
     * @param list<PostedWeek> $rows
     * @param list<PostedWeek> $savedRows
     *
     * @return list<PageWeek>
     */
    public static function of(array $rows, array $savedRows, null|string $refusedRoundId = null): array
    {
        $savedWeeks = [];
        $savedRoundIds = [];
        $anchors = [];

        foreach ($savedRows as $saved) {
            $savedWeeks[strtolower($saved['id'])] = $saved;

            foreach ($saved['rounds'] as $round) {
                $savedRoundIds[strtolower($round['roundId'])] = true;
            }
        }

        $weeks = [];

        foreach ($rows as $row) {
            $saved = $savedWeeks[strtolower($row['id'])] ?? null;
            $savedNights = $saved !== null ? self::nights($saved['rounds']) : [];
            $nights = [];

            foreach (self::nights($row['rounds']) as $key => $night) {
                $before = $savedNights[$key] ?? null;
                $anchor = self::anchor($night['roundId']);
                $anchors[$anchor] = ($anchors[$anchor] ?? 0) + 1;
                $nights[] = [
                    ...$night,
                    'open' => $before === null || self::sorted($before['divisionIds']) !== self::sorted($night['divisionIds']) || strtolower($night['roundId']) === $refusedRoundId,
                    'saved' => isset($savedRoundIds[$night['roundId']]),
                    // The first row of a night keeps the plain id
                    'anchor' => $anchor . ($anchors[$anchor] > 1 ? '-' . $anchors[$anchor] : ''),
                ];
            }

            $weeks[] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'startsOn' => $row['startsOn'],
                'counts' => $row['counts'],
                'open' => $saved === null || $saved['name'] !== $row['name'] || $saved['startsOn'] !== $row['startsOn'] || $saved['counts'] !== $row['counts'],
                'nights' => $nights,
            ];
        }

        return $weeks;
    }

    /**
     * The page's id of a night - where a link or a save lands
     */
    public static function anchor(string $roundId): string
    {
        return 'night-' . strtolower($roundId);
    }

    /**
     * How many saved rows each night has on the page - two divisions of one night in different weeks, or at two places
     *
     * @param list<PageWeek> $weeks
     *
     * @return array<string, int> by round id
     */
    public static function rowsOfNights(array $weeks): array
    {
        $rows = [];

        foreach ($weeks as $week) {
            foreach ($week['nights'] as $night) {
                if ($night['saved']) {
                    $rows[$night['roundId']] = ($rows[$night['roundId']] ?? 0) + 1;
                }
            }
        }

        return $rows;
    }

    /**
     * Nights in the order they are played; at the same time by division, whatever order they came into the week.
     *
     * @param list<PageWeek> $weeks
     * @param array<string, LeagueNight> $nights
     * @param list<LeagueDivision> $divisions
     *
     * @return list<PageWeek>
     */
    public static function inOrder(array $weeks, array $nights, array $divisions): array
    {
        $order = array_flip(array_map(static fn (LeagueDivision $division): string => $division->id->toString(), $divisions));
        $keyOf = static fn (array $night): array => [
            isset($nights[$night['roundId']]) ? $nights[$night['roundId']]->startsAt->getTimestamp() : PHP_INT_MAX,
            min([PHP_INT_MAX, ...array_map(static fn (string $id): int => $order[$id] ?? PHP_INT_MAX, $night['divisionIds'])]),
            $night['place'],
            $night['roundId'],
        ];

        return array_map(static function (array $week) use ($keyOf): array {
            usort($week['nights'], static fn (array $a, array $b): int => $keyOf($a) <=> $keyOf($b));

            return $week;
        }, $weeks);
    }

    /**
     * What the page says next to each night anyway (LeagueNightName).
     *
     * @param list<PageWeek> $weeks
     * @param list<LeagueDivision> $divisions
     * @param list<LeagueGroup> $sides
     *
     * @return array<string, list<string>> round id => texts
     */
    public static function shownBeside(array $weeks, array $divisions, array $sides, LeagueWords $leagueWords, LeagueSeasonWord $word): array
    {
        $names = array_map(static fn (LeagueDivision|LeagueGroup $item): string => $item->name, [...$divisions, ...$sides]);
        $shown = [];
        $places = array_values(array_unique(array_merge(...array_map(static fn (array $week): array => array_column($week['nights'], 'place'), $weeks))));

        foreach ($weeks as $position => $week) {
            foreach ($week['nights'] as $night) {
                $shown[$night['roundId']] = [
                    ...$shown[$night['roundId']] ?? $names,
                    $week['name'],
                    $leagueWords->trans('league_manage.week_label', $word, ['%n%' => $position + 1]),
                    // Named after another of the league's places: the night has moved, its name has not
                    ...$night['place'] !== '' ? $places : [],
                    ...$night['makeUp'] ? ['make-up', $leagueWords->trans('league_manage.weeks.make_up', $word)] : [],
                ];
            }
        }

        return $shown;
    }

    /**
     * @param list<PageWeek> $weeks
     *
     * @return list<string>
     */
    public static function roundIds(array $weeks): array
    {
        return array_values(array_unique(array_merge(...array_map(static fn (array $week): array => array_column($week['nights'], 'roundId'), $weeks))));
    }

    /**
     * @param list<PostedRound> $rounds
     *
     * @return array<string, array{roundId: string, divisionIds: list<string>, makeUp: bool, place: string, sideId: null|string}>
     */
    private static function nights(array $rounds): array
    {
        $nights = [];

        foreach ($rounds as $round) {
            $key = implode('|', [strtolower($round['roundId']), $round['makeUp'] ? '1' : '0', LeaguePlaceName::key($round['place']), strtolower($round['sideId'] ?? '')]);
            $nights[$key] ??= ['roundId' => strtolower($round['roundId']), 'divisionIds' => [], 'makeUp' => $round['makeUp'], 'place' => $round['place'], 'sideId' => $round['sideId']];

            if ($round['divisionId'] !== null) {
                $nights[$key]['divisionIds'][] = strtolower($round['divisionId']);
            }
        }

        return $nights;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private static function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
