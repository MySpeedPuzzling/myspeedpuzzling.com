<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\ParticipantNames;

use SpeedPuzzling\Web\Value\ParticipantNameOrder;
use SpeedPuzzling\Web\Value\SearchText;

/**
 * "Jan Mikeš" → "Jan M." - the one rule of shortened names (docs/features/competitions-management/
 * participant-names-privacy.md "The shortened name"). Built over every name of one event, so two people who would both
 * be "Jessica S." get as many letters of their last names as tells them apart ("Jessica Sm.", "Jessica Sc.") - the same
 * on every public page of the event. Pure: no clock, no database.
 *
 * - The last name is the last word ("First Last") or the first word ("Last First") - ParticipantNameOrder; a name with
 *   a comma is "Last, First" whatever the order says. The output is always the first name(s) + the shortened last name.
 * - A name of one word has no last name to hide and stays as it is; an initial ("Jan M.") stays one letter.
 * - At most all letters but one of a last name are shown: a last name that starts another one ("Smith", "Smithson")
 *   is never written out whole - the two may then stay alike.
 * - Two people typed with the same full name stay alike: nothing tells them apart but their results.
 */
final class ShortenedNames
{
    /** @var array<string, int> the name's key => how many letters of its last name are shown */
    private array $letters = [];

    /**
     * @param iterable<string> $names every name of the event (participants, imported names) - the set shortened names
     *     are told apart in
     */
    public function __construct(
        iterable $names,
        private readonly ParticipantNameOrder $order,
    ) {
        /** @var array<string, array<string, string>> $groups "given|first letter" => last name key => last name */
        $groups = [];

        foreach ($names as $name) {
            [$given, $last] = self::split($name, $order);

            if ($last === '') {
                continue;
            }

            $groups[self::groupKey($given, $last)][SearchText::fold($last)] = self::bare($last);
        }

        foreach ($groups as $groupKey => $lastNames) {
            foreach ($lastNames as $lastKey => $lastName) {
                $this->letters[$groupKey . '|' . $lastKey] = self::lettersTellingApart($lastName, $lastNames);
            }
        }
    }

    public function shorten(string $name): string
    {
        [$given, $last] = self::split($name, $this->order);

        if ($last === '') {
            return $given;
        }

        $letters = $this->letters[self::groupKey($given, $last) . '|' . SearchText::fold($last)] ?? 1;

        return $given . ' ' . self::prefix(self::bare($last), $letters) . '.';
    }

    /**
     * The given name(s) and the last name of a name, whitespace tidied; the last name is '' for a name of one word.
     *
     * @return array{string, string}
     */
    public static function split(string $name, ParticipantNameOrder $order): array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        // "Mikeš, Jan" - the comma says which part is the last name
        if (str_contains($name, ',')) {
            [$last, $given] = array_map('trim', explode(',', $name, 2));

            if ($last !== '' && $given !== '') {
                return [$given, $last];
            }

            $name = trim(str_replace(',', ' ', $name));
            $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        }

        $words = explode(' ', $name);

        if (count($words) < 2) {
            return [$name, ''];
        }

        if ($order === ParticipantNameOrder::LastFirst) {
            $last = array_shift($words);

            return [implode(' ', $words), $last];
        }

        $last = array_pop($words);

        return [implode(' ', $words), $last];
    }

    /**
     * The fewest letters of $lastName (at most all but one) whose start differs from every other last name of its group
     * at the same length - the cap when none does.
     *
     * @param array<string, string> $lastNames the group's last names by key
     */
    private static function lettersTellingApart(string $lastName, array $lastNames): int
    {
        $cap = self::cap($lastName);
        $longest = max(self::length($lastName), ...array_values(array_map(self::length(...), $lastNames)));

        for ($letters = 1; $letters <= $longest; $letters++) {
            $own = SearchText::fold(self::prefix($lastName, $letters));
            $unique = true;

            foreach ($lastNames as $other) {
                if (SearchText::fold($other) === SearchText::fold($lastName)) {
                    continue;
                }

                if (SearchText::fold(self::prefix($other, $letters)) === $own) {
                    $unique = false;

                    break;
                }
            }

            if ($unique) {
                return min($letters, $cap);
            }

            if ($letters >= $cap) {
                return $cap;
            }
        }

        return $cap;
    }

    private static function groupKey(string $given, string $last): string
    {
        return SearchText::fold($given) . '|' . SearchText::fold(self::prefix(self::bare($last), 1));
    }

    /**
     * The first $letters letters (capped), the first one a capital - "smith" → "Sm".
     */
    private static function prefix(string $lastName, int $letters): string
    {
        $part = self::substring($lastName, 0, min($letters, self::cap($lastName)));
        $first = self::substring($part, 0, 1);

        return mb_strtoupper($first) . self::substring($part, 1, null);
    }

    /**
     * All letters but one, at least one - "M" and "M." stay one letter.
     */
    private static function cap(string $lastName): int
    {
        return max(1, self::length($lastName) - 1);
    }

    /**
     * The last name without the dot of an initial ("M." → "M").
     */
    private static function bare(string $lastName): string
    {
        $bare = rtrim($lastName, '.');

        return $bare !== '' ? $bare : $lastName;
    }

    private static function length(string $text): int
    {
        $length = grapheme_strlen($text);

        return is_int($length) ? $length : mb_strlen($text);
    }

    private static function substring(string $text, int $start, null|int $length): string
    {
        $part = grapheme_substr($text, $start, $length);

        return is_string($part) ? $part : mb_substr($text, $start, $length);
    }
}
