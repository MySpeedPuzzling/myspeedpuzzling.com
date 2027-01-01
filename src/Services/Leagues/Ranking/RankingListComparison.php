<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use SpeedPuzzling\Web\Entity\LeagueRankingPoint;
use SpeedPuzzling\Web\Results\League\Ranking\RankingListDiff;
use SpeedPuzzling\Web\Value\ParticipantNames\DeletedName;
use SpeedPuzzling\Web\Value\SearchText;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine;

/**
 * Which row of a list is which line of the ranking already (docs/features/leagues/ranking.md "The same list again") - the
 * organiser's list grows and is brought again after every event, so only what differs is written, and every line keeps its
 * person. Pure; the preview and the import ask the same.
 *
 * The same name at the same event is the same line, in whatever order the rows are. Of what is left over on both sides,
 * one thing put right is still the same line: the day or the name of the event, or a typo in the person's name.
 */
final class RankingListComparison
{
    /**
     * @param list<LeagueRankingPoint> $stored
     * @param array<int, RankingImportedLine> $rows
     *
     * @return array<int, LeagueRankingPoint> row => the line, of those whose name was deleted and that are still in the list
     */
    private static function nameless(array $stored, array $rows): array
    {
        $nameless = [];

        foreach ($stored as $point) {
            if (DeletedName::is($point->name) === false) {
                continue;
            }

            foreach ($rows as $row => $line) {
                if (!isset($nameless[$row]) && $line->scope() === $point->importScope) {
                    $nameless[$row] = $point;

                    break;
                }
            }
        }

        return $nameless;
    }

    /**
     * @param list<LeagueRankingPoint> $stored the lines of the list as it was brought before; none = a new list
     * @param array<int, RankingImportedLine> $rows
     */
    public static function of(array $stored, array $rows): RankingListDiff
    {
        $lines = [];
        $points = [];
        $renamed = [];
        $moved = [];
        $left = [];
        $nameless = self::nameless($stored, $rows);
        $rows = array_diff_key($rows, $nameless);

        foreach ($stored as $point) {
            // Their name was deleted for good (hidden-names.md): the line stays as it is while the list has it
            if (in_array($point, $nameless, true)) {
                continue;
            }

            $left[$point->nameKey . '|' . $point->importedEventKey()][] = $point;
        }

        $groups = [];

        foreach ($rows as $row => $line) {
            $groups[$line->nameKey . '|' . $line->eventKey()][$row] = $line;
        }

        foreach ($groups as $key => $group) {
            $theirs = $left[$key] ?? [];
            $pairs = self::pairs($theirs, $group);
            $left[$key] = array_values(array_diff_key($theirs, array_flip($pairs)));
            $free = range(1, count($group) + count($theirs) + max(array_map(static fn (RankingImportedLine $line): int => $line->occurrence, $group)));

            foreach ($pairs as $row => $index) {
                $points[$row] = $theirs[$index];

                foreach ($free as $at => $occurrence) {
                    if ($group[$row]->occurring($occurrence)->scope() === $theirs[$index]->importScope) {
                        $lines[$row] = $group[$row]->occurring($occurrence);
                        unset($free[$at]);

                        break;
                    }
                }
            }

            // As the list itself counts them, where the old lines leave that
            foreach ($group as $row => $line) {
                $at = array_search($line->occurrence, $free, true);

                if (!isset($lines[$row]) && $at !== false) {
                    $lines[$row] = $line;
                    unset($free[$at]);
                }
            }

            foreach ($group as $row => $line) {
                $lines[$row] ??= $line->occurring((int) array_shift($free));
            }
        }

        $left = array_merge(...array_values($left));
        $new = array_diff_key($rows, $points);

        foreach (
            [
                static fn (string $nameKey, string $event, string $day): string => $nameKey . '|' . SearchText::fold($event),
                static fn (string $nameKey, string $event, string $day): string => $nameKey . '|' . $day,
            ] as $keyOf
        ) {
            $was = self::only($left, static fn (LeagueRankingPoint $point): string => $keyOf($point->nameKey, (string) $point->eventName, $point->day->format('Y-m-d')));
            $is = self::only($new, static fn (RankingImportedLine $line): string => $keyOf($line->nameKey, $line->eventName, $line->day));

            foreach (array_intersect_key($is, $was) as $key => $row) {
                $point = $left[$was[$key]];
                $points[$row] = $point;
                $moved[$point->id->toString()] = $point->importedEventKey();
                unset($left[$was[$key]], $new[$row]);
            }
        }

        foreach (self::typos($left, $new) as $row => $index) {
            $points[$row] = $left[$index];
            $renamed[$left[$index]->id->toString()] = true;
            unset($left[$index]);
        }

        ksort($lines);

        return new RankingListDiff($lines, $points, array_values($left), $renamed, $moved, $nameless);
    }

    /**
     * Rows of one name at one event: the ones that say the same first, then in their order.
     *
     * @param list<LeagueRankingPoint> $points
     * @param array<int, RankingImportedLine> $rows
     *
     * @return array<int, int> row => index of the point
     */
    private static function pairs(array $points, array $rows): array
    {
        $pairs = [];

        foreach ([true, false] as $alikeOnly) {
            foreach ($rows as $row => $line) {
                if (isset($pairs[$row])) {
                    continue;
                }

                foreach ($points as $index => $point) {
                    if (!in_array($index, $pairs, true) && ($alikeOnly === false || [$point->points, $point->place, $point->country] === [$line->points, $line->place, $line->country])) {
                        $pairs[$row] = $index;

                        break;
                    }
                }
            }
        }

        return $pairs;
    }

    /**
     * @template T of LeagueRankingPoint|RankingImportedLine
     *
     * @param array<int, T> $items
     * @param callable(T): string $keyOf
     *
     * @return array<string, int> key => index, of the keys that are there once
     */
    private static function only(array $items, callable $keyOf): array
    {
        $indexes = [];

        foreach ($items as $index => $item) {
            $indexes[$keyOf($item)][] = $index;
        }

        return array_map(static fn (array $of): int => $of[0], array_filter($indexes, static fn (array $of): bool => count($of) === 1));
    }

    /**
     * @param array<int, LeagueRankingPoint> $left
     * @param array<int, RankingImportedLine> $new
     *
     * @return array<int, int> row => index of the point: a name that was typed wrong, when it can be only that one
     */
    private static function typos(array $left, array $new): array
    {
        $byEvent = [];

        foreach ($left as $index => $point) {
            $byEvent[$point->importedEventKey()][] = $index;
        }

        $found = [];

        foreach ($new as $row => $line) {
            $alike = array_values(array_filter($byEvent[$line->eventKey()] ?? [], static fn (int $index): bool => RankingNames::alike($left[$index]->nameKey, $line->nameKey)));

            if (count($alike) === 1) {
                $found[$row] = $alike[0];
            }
        }

        $times = array_count_values($found);

        return array_filter($found, static fn (int $index): bool => $times[$index] === 1);
    }
}
