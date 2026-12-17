<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\League\Ranking\RankingLineInput;
use SpeedPuzzling\Web\Results\League\Ranking\RankingLineVerdict;
use SpeedPuzzling\Web\Results\League\Ranking\RankingPersonInput;
use SpeedPuzzling\Web\Results\League\Ranking\RankingResolvedRules;
use SpeedPuzzling\Web\Results\League\Ranking\RankingRow;
use SpeedPuzzling\Web\Results\League\Ranking\RankingTable;
use SpeedPuzzling\Web\Value\League\Ranking\RankingLineStatus;
use SpeedPuzzling\Web\Value\League\Ranking\RankingTogether;

/**
 * Adds up a ranking over time (docs/features/leagues/ranking.md) - pure, over plain lines of points, no clock and no
 * database:
 *
 * 1. lines older than the period are set aside;
 * 2. the count policy of the leagues says how many of the person's events in the period count - the best ones, the later
 *    of two equal ones first; a line standing for several events counts with as many of them as still fit, each worth
 *    its share of the line's points;
 * 3. the events that count are added up, or averaged;
 * 4. whoever has the fewest events needed gets a place: more points first, the same points = the same place and
 *    the next one left out (1, 2, 2, 4).
 */
final class RankingCalculator
{
    /**
     * @param iterable<RankingPersonInput> $people a person without an event in the period is in neither list
     */
    public static function compute(RankingResolvedRules $rules, iterable $people, DateTimeImmutable $today): RankingTable
    {
        $firstDay = $rules->firstDay($today)?->format('Y-m-d');
        $needed = $rules->eventsNeeded();
        /** @var list<RankingRow> $enough */
        $enough = [];
        $notRanked = [];

        foreach ($people as $person) {
            $row = self::row($rules, $person, $firstDay, $needed);

            if ($row === null) {
                continue;
            }

            if ($row->toGo > 0) {
                $notRanked[] = $row;

                continue;
            }

            $enough[] = $row;
        }

        usort($notRanked, static fn (RankingRow $a, RankingRow $b): int => $a->toGo <=> $b->toGo ?: $b->total <=> $a->total ?: strcmp($a->personId, $b->personId));

        return new RankingTable(self::ranked($enough), $notRanked);
    }

    /**
     * What each line of a person counts for, in the order given.
     *
     * @param list<RankingLineInput> $lines
     *
     * @return array<string, RankingLineVerdict> line id => verdict
     */
    public static function verdicts(RankingResolvedRules $rules, array $lines, DateTimeImmutable $today): array
    {
        $firstDay = $rules->firstDay($today)?->format('Y-m-d');
        $inPeriod = self::inPeriod($lines, $firstDay);
        $used = self::used($rules, $inPeriod);
        $verdicts = [];

        foreach ($lines as $line) {
            $events = $used[$line->id] ?? 0;
            $verdicts[$line->id] = new RankingLineVerdict(match (true) {
                $firstDay !== null && $line->day < $firstDay => RankingLineStatus::OlderThanPeriod,
                $events === 0 => RankingLineStatus::NotAmongBest,
                $events < $line->events => RankingLineStatus::PartlyCounted,
                default => RankingLineStatus::Counted,
            }, $events);
        }

        return $verdicts;
    }

    private static function row(RankingResolvedRules $rules, RankingPersonInput $person, null|string $firstDay, int $needed): null|RankingRow
    {
        $inPeriod = self::inPeriod($person->lines, $firstDay);

        if ($inPeriod === []) {
            return null;
        }

        $used = self::used($rules, $inPeriod);
        $played = 0;
        $counted = 0;
        $sum = 0.0;

        foreach ($inPeriod as $line) {
            $events = $used[$line->id];
            $played += $line->events;
            $counted += $events;
            $sum += $line->points * $events / $line->events;
        }

        return new RankingRow(
            personId: $person->personId,
            place: null,
            total: (int) round($rules->together === RankingTogether::Average ? $sum / max(1, $counted) : $sum),
            played: $played,
            counted: $counted,
            toGo: max(0, $needed - $played),
        );
    }

    /**
     * @param list<RankingLineInput> $lines
     *
     * @return list<RankingLineInput>
     */
    private static function inPeriod(array $lines, null|string $firstDay): array
    {
        return $firstDay === null ? $lines : array_values(array_filter($lines, static fn (RankingLineInput $line): bool => $line->day >= $firstDay));
    }

    /**
     * How many events of each line count.
     *
     * @param list<RankingLineInput> $lines of the period
     *
     * @return array<string, int> line id => events
     */
    private static function used(RankingResolvedRules $rules, array $lines): array
    {
        $left = $rules->eventsCounting(array_sum(array_map(static fn (RankingLineInput $line): int => $line->events, $lines)));
        usort($lines, static fn (RankingLineInput $a, RankingLineInput $b): int => $b->points * $a->events <=> $a->points * $b->events
            ?: $b->day <=> $a->day
            ?: $a->id <=> $b->id);
        $used = [];

        foreach ($lines as $line) {
            $used[$line->id] = min($left, $line->events);
            $left -= $used[$line->id];
        }

        return $used;
    }

    /**
     * @param list<RankingRow> $rows
     *
     * @return list<RankingRow>
     */
    private static function ranked(array $rows): array
    {
        usort($rows, static fn (RankingRow $a, RankingRow $b): int => $b->total <=> $a->total ?: strcmp($a->personId, $b->personId));
        $ranked = [];
        $place = 0;

        foreach ($rows as $index => $row) {
            if ($index === 0 || $rows[$index - 1]->total !== $row->total) {
                $place = $index + 1;
            }

            $ranked[] = new RankingRow($row->personId, $place, $row->total, $row->played, $row->counted, $row->toGo);
        }

        return $ranked;
    }
}
