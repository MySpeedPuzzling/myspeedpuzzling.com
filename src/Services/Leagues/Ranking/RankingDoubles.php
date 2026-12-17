<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\League\Ranking\RankingDoublesFound;
use SpeedPuzzling\Web\Results\League\Ranking\RankingPairFound;
use SpeedPuzzling\Web\Results\League\Ranking\RankingSourceLine;
use SpeedPuzzling\Web\Value\SearchText;
use SpeedPuzzling\Web\Value\League\Ranking\RankingPairAnswer;

/**
 * Finds the events a ranking has twice (docs/features/leagues/ranking.md "One event from two sources"): the same person with
 * points of a list and of published results - or of two lists - on one day, at an event of the same or a similar name.
 * Whichever came first. Pure.
 *
 * - Names alike, at most a day apart: it counts once - published results before a list, the newer list before an older
 *   one - and the organiser is asked.
 * - Another name, but the same day and mostly the same people: both count, and the organiser is asked.
 * - The organiser's answer is about the pair of events, so it holds for everybody in them.
 */
final class RankingDoubles
{
    // Fewer have met by chance
    private const int SAME_PEOPLE_MIN = 2;

    /**
     * @param array<array-key, RankingSourceLine> $lines of people - a line that waits counts for nobody
     * @param array<string, RankingPairAnswer> $answers RankingPairFound::key() => answer
     */
    public static function of(array $lines, array $answers): RankingDoublesFound
    {
        $byPerson = [];
        $peopleOf = [];

        foreach ($lines as $key => $line) {
            $byPerson[$line->personId][$key] = $line;
            $peopleOf[$line->eventKey][$line->personId] = true;
        }

        /** @var array<string, array{RankingSourceLine, RankingSourceLine, array<string, true>}> $pairs */
        $pairs = [];
        /** @var array<string, list<array{array-key, array-key, string}>> $meetings person => lines of two sources about one day */
        $meetings = [];

        foreach ($byPerson as $personId => $theirs) {
            $personId = (string) $personId;

            foreach (self::meetings($theirs) as [$key, $otherKey]) {
                [$brought, $other] = [$theirs[$key], $theirs[$otherKey]];
                $pairKey = RankingPairFound::keyOf($brought->eventKey, $other->eventKey);
                $pairs[$pairKey] ??= [$brought, $other, []];

                // One event in three lists is one pair: the same two lists name it at every count, whatever the order of the lines
                if ([$brought->listId ?? '', $other->listId ?? ''] < [$pairs[$pairKey][0]->listId ?? '', $pairs[$pairKey][1]->listId ?? '']) {
                    [$pairs[$pairKey][0], $pairs[$pairKey][1]] = [$brought, $other];
                }

                $pairs[$pairKey][2][$personId] = true;
                $meetings[$personId][] = [$key, $otherKey, $pairKey];
            }
        }

        $found = [];
        $once = [];

        foreach ($pairs as $pairKey => [$brought, $other, $people]) {
            $alike = self::alike($brought, $other);
            $fewest = min(count($peopleOf[$brought->eventKey]), count($peopleOf[$other->eventKey]));

            if ($alike === false && !isset($answers[$pairKey]) && ($brought->day !== $other->day || count($people) < self::SAME_PEOPLE_MIN || count($people) * 2 < $fewest)) {
                continue;
            }

            $found[$pairKey] = new RankingPairFound($brought->eventKey, $other->eventKey, ['name' => $brought->eventName, 'day' => $brought->day, 'list' => $brought->listId], ['name' => $other->eventName, 'day' => $other->day, 'list' => $other->listId], $other->listId === null, $alike, count($people));

            if (isset($answers[$pairKey]) ? $answers[$pairKey] !== RankingPairAnswer::Both : $alike) {
                $once[$pairKey] = $answers[$pairKey] ?? RankingPairAnswer::Same;
            }
        }

        $doubles = [];

        foreach ($meetings as $personId => $theirs) {
            $doubles += self::ranked($byPerson[$personId], array_values(array_filter($theirs, static fn (array $meeting): bool => isset($once[$meeting[2]]))), $once);
        }

        return new RankingDoublesFound($doubles, $found);
    }

    /**
     * @param array<array-key, RankingSourceLine> $lines of one person
     *
     * @return list<array{array-key, array-key}> a line of a list, and a line of another source at most a day away
     */
    private static function meetings(array $lines): array
    {
        $sources = [];

        foreach ($lines as $line) {
            $sources[$line->listId ?? ''] = true;
        }

        if (count($sources) < 2) {
            return [];
        }

        $byDay = [];

        foreach ($lines as $key => $line) {
            $byDay[$line->day][] = $key;
        }

        $meetings = [];

        foreach ($lines as $key => $line) {
            if ($line->listId === null) {
                continue;
            }

            $day = new DateTimeImmutable($line->day);

            foreach ([$line->day, $day->modify('-1 day')->format('Y-m-d'), $day->modify('+1 day')->format('Y-m-d')] as $near) {
                foreach ($byDay[$near] ?? [] as $otherKey) {
                    $other = $lines[$otherKey];

                    // Two lists: once, in an order of their own
                    if ($other->listId !== $line->listId && ($other->listId === null || [$line->eventKey, $line->listId] < [$other->eventKey, $other->listId])) {
                        $meetings[] = [$key, $otherKey];
                    }
                }
            }
        }

        return $meetings;
    }

    /**
     * @param array<array-key, RankingSourceLine> $lines of one person
     * @param list<array{array-key, array-key, string}> $meetings the ones that are one event
     * @param array<string, RankingPairAnswer> $once
     *
     * @return array<array-key, array{string, int}>
     */
    private static function ranked(array $lines, array $meetings, array $once): array
    {
        $group = [];
        $preferred = [];

        foreach ($meetings as [$key, $otherKey, $pairKey]) {
            $one = $group[$key] ?? $key;
            $two = $group[$otherKey] ?? $otherKey;
            $group[$key] = $group[$otherKey] = $one;

            foreach ($group as $of => $in) {
                if ($in === $two) {
                    $group[$of] = $one;
                }
            }

            if ($once[$pairKey] === RankingPairAnswer::Brought) {
                $preferred[$key] = true;
            }
        }

        $groups = [];

        foreach ($group as $key => $of) {
            $groups[$of][] = $key;
        }

        $doubles = [];

        foreach ($groups as $keys) {
            $strength = [];

            foreach ($keys as $key) {
                $line = $lines[$key];
                $strength[$key] = [isset($preferred[$key]) ? 2 : ($line->listId === null ? 1 : 0), $line->listId === null ? '' : $line->listOrder];
            }

            $order = array_values(array_unique($strength, SORT_REGULAR));
            rsort($order);
            $eventKeys = array_map(static fn (int|string $key): string => $lines[$key]->eventKey, $keys);
            sort($eventKeys);

            foreach ($keys as $key) {
                $doubles[$key] = [$eventKeys[0], (int) array_search($strength[$key], $order, true)];
            }
        }

        return $doubles;
    }

    private static function alike(RankingSourceLine $brought, RankingSourceLine $other): bool
    {
        $name = SearchText::fold($brought->eventName);
        $otherName = SearchText::fold($other->eventName);

        if ($name === $otherName) {
            return true;
        }

        [$words, $numbers] = self::words($name);
        [$otherWords, $otherNumbers] = self::words($otherName);

        // "Monthly 3" and "Monthly 4"
        if ($words === [] || $otherWords === [] || ($numbers !== [] && $otherNumbers !== [] && $numbers !== $otherNumbers)) {
            return false;
        }

        $fewest = min(count($words), count($otherWords));
        $common = count(array_intersect($words, $otherWords));

        return $common === $fewest || ($fewest > 3 && $common >= $fewest - 1) || ($fewest === 1 && (str_contains($words[0], $otherWords[0]) || str_contains($otherWords[0], $words[0])));
    }

    /**
     * @return array{list<string>, list<string>} its words, and its numbers without the year
     */
    private static function words(string $name): array
    {
        $words = [];
        $numbers = [];

        foreach (preg_split('/[^\p{L}\p{N}]+/u', $name, flags: PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (preg_match('/^(?:19|20)\d\d$/', $word) === 1) {
                continue;
            }

            if (preg_match('/^\d+/', $word, $number) === 1) {
                $numbers[] = ltrim($number[0], '0');
            } else {
                $words[] = $word;
            }
        }

        sort($numbers);

        return [array_values(array_unique($words)), $numbers];
    }
}
