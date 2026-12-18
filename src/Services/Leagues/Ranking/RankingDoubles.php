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
 * - The same name (the same words and numbers, in any order, the year left out) on the same day: it counts once -
 *   published results before a list, the newer list before an older one - and the organiser is asked.
 * - A similar name (one name's words inside the other's) or a day apart: both count, and the organiser is asked. A number
 *   or a stage word ("final", "semi", "round") that only one of them has makes another event: "Spring Open" and
 *   "Spring Open Final" are not alike.
 * - Another name, but the same day and mostly the same people: both count, and the organiser is asked.
 * - The organiser's answer is about the pair of events, so it holds for everybody in them.
 */
final class RankingDoubles
{
    // Fewer have met by chance
    private const int SAME_PEOPLE_MIN = 2;

    // The double keys of lines out by the organiser's answer - for everybody of that event, also those of one source only
    public const string OUT_LIST_LOSES = 'out:results';
    public const string OUT_RESULTS_LOSE = 'out:brought';
    public const string OUT_OLDER_LIST = 'out:newer';

    // A word that makes a part of an event an event of its own (folded, in the six languages)
    private const array STAGES = ['final', 'finals', 'finale', 'semi', 'semifinal', 'semifinals', 'semifinale', 'halbfinale', 'round', 'heat', 'heats', 'kolo', 'runde', 'ronda', 'manche', 'qualification', 'quali', 'kvalifikace', '決勝', '準決勝', '予選'];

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
            $alike = self::same($brought, $other);
            $fewest = min(count($peopleOf[$brought->eventKey]), count($peopleOf[$other->eventKey]));

            if ($alike === false && self::alike($brought, $other) === false && !isset($answers[$pairKey]) && ($brought->day !== $other->day || count($people) < self::SAME_PEOPLE_MIN || count($people) * 2 < $fewest)) {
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

        // The organiser's answer is about the event, not about the people of both sources: the side that does not count
        // counts for nobody - also for those only it has (Jan, 2026-12-18)
        foreach ($found as $pairKey => $pair) {
            $answer = $answers[$pairKey] ?? null;

            if ($answer === null || $answer === RankingPairAnswer::Both) {
                continue;
            }

            // Against published results the whole side goes, in every list that has the event - also over a line that is
            // counted once with another list (the calculator never picks an `out:` line, the rest of its group still does)
            if ($pair->isResults) {
                [$outKey, $why] = $answer === RankingPairAnswer::Brought ? [$pair->otherKey, self::OUT_RESULTS_LOSE] : [$pair->broughtKey, self::OUT_LIST_LOSES];

                foreach ($lines as $key => $line) {
                    if ($line->eventKey === $outKey && ($line->listId === null) === ($why === self::OUT_RESULTS_LOSE)) {
                        $doubles[$key] = [$why, 1];
                    }
                }

                continue;
            }

            [$out, $why] = self::olderList($lines, $pair);

            foreach ($lines as $key => $line) {
                if (!isset($doubles[$key]) && [$line->eventKey, $line->listId] === $out) {
                    $doubles[$key] = [$why, 1];
                }
            }
        }

        return new RankingDoublesFound($doubles, $found);
    }

    /**
     * A line of an event the organiser said counts from elsewhere: its double key says from where.
     */
    public static function isOut(null|string $doubleKey): bool
    {
        return $doubleKey !== null && str_starts_with($doubleKey, 'out:');
    }

    /**
     * @param array<array-key, RankingSourceLine> $lines
     *
     * @return array{array{string, null|string}, string} the event and list that do not count, and why
     */
    private static function olderList(array $lines, RankingPairFound $pair): array
    {
        $orderOf = [];

        foreach ($lines as $line) {
            if ($line->listId !== null) {
                $orderOf[$line->listId] = $line->listOrder;
            }
        }

        $brought = $pair->brought['list'] ?? null;
        $other = $pair->other['list'] ?? null;

        return ($orderOf[(string) $brought] ?? '') < ($orderOf[(string) $other] ?? '')
            ? [[$pair->broughtKey, $brought], self::OUT_OLDER_LIST]
            : [[$pair->otherKey, $other], self::OUT_OLDER_LIST];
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

    /**
     * One event without asking: the same words and numbers on the same day.
     */
    private static function same(RankingSourceLine $brought, RankingSourceLine $other): bool
    {
        if ($brought->day !== $other->day) {
            return false;
        }

        [$words, $numbers] = self::words(SearchText::fold($brought->eventName));
        [$otherWords, $otherNumbers] = self::words(SearchText::fold($other->eventName));
        sort($words);
        sort($otherWords);

        return $words !== [] && $words === $otherWords && $numbers === $otherNumbers;
    }

    /**
     * Maybe one event - asked about, both count until then.
     */
    private static function alike(RankingSourceLine $brought, RankingSourceLine $other): bool
    {
        [$words, $numbers] = self::words(SearchText::fold($brought->eventName));
        [$otherWords, $otherNumbers] = self::words(SearchText::fold($other->eventName));

        // "Monthly 3" and "Monthly 4", "Spring Open" and "Spring Open 2", "Spring Open" and "Spring Open Final"
        if ($words === [] || $otherWords === [] || $numbers !== $otherNumbers || self::stages($words) !== self::stages($otherWords)) {
            return false;
        }

        $fewest = min(count($words), count($otherWords));
        $common = count(array_intersect($words, $otherWords));

        return $common === $fewest || ($fewest > 3 && $common >= $fewest - 1) || ($fewest === 1 && (str_contains($words[0], $otherWords[0]) || str_contains($otherWords[0], $words[0])));
    }

    /**
     * @param list<string> $words
     *
     * @return list<string>
     */
    private static function stages(array $words): array
    {
        $stages = array_values(array_intersect($words, self::STAGES));
        sort($stages);

        return $stages;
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
