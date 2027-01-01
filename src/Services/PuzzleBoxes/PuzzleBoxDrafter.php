<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleBoxes;

use SpeedPuzzling\Web\Entity\PuzzleBox;
use SpeedPuzzling\Web\Entity\PuzzleBoxItem;
use SpeedPuzzling\Web\Value\PuzzleBoxDraft;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleToBox;

/**
 * Works out a box from the names of its puzzles: what they begin with is its name, "Day 7" / "Bag C" / "2 of 4" their
 * labels and order, "4 x 500" how many are inside, and one puzzle as big as all the others together is all of them as
 * one picture.
 */
final class PuzzleBoxDrafter
{
    // What numbers the puzzles of a box, also how a brand marks the bags of a big one
    private const string WORDS = 'day|door|part|tag|teil|den|část|jour|partie|día|parte|no\.?|bag|section|beutel|abschnitt|sachet|sac|bolsa|sección|sáček|pytlík|sekce';
    // A letter is a capital of its own: neither "TEILE" nor "Jour d'été" is one
    private const string NUMBERED = '~\b(?<word>' . self::WORDS . '|box|vol\.?|#)\s*(?<number>\d{1,3}|[ivx]{1,4}|(?<=\s)(?-i:[A-J])(?![\'’]))\b~iu';
    private const string OF = '~\b(?<number>\d{1,2})\s?(?:/|of)\s?(?<count>\d{1,2})\b~iu';
    private const string TRAILING = '~(?:^|[\s:\-–#])(?<number>\d{1,2})$~u';
    private const string HOW_MANY = '~\b(\d{1,2})\s?[-–]?\s?in\s?[-–]?\s?1\b|\b(\d{1,2})\s?[x×]\s?\d{2,4}\b~iu';

    /**
     * @param list<PuzzleToBox> $puzzles
     */
    public static function draft(array $puzzles): PuzzleBoxDraft
    {
        $labels = self::labels($puzzles);
        $wholeId = self::wholeAsOne($puzzles, $labels);
        $inside = array_values(array_filter($puzzles, static fn (PuzzleToBox $puzzle): bool => $puzzle->puzzleId !== $wholeId));
        $numbers = self::numbers($labels);

        usort($puzzles, static fn (PuzzleToBox $a, PuzzleToBox $b): int =>
            [$a->puzzleId === $wholeId, $numbers[$a->puzzleId] ?? PHP_INT_MAX] <=> [$b->puzzleId === $wholeId, $numbers[$b->puzzleId] ?? PHP_INT_MAX]
            ?: strnatcasecmp($a->name, $b->name));

        $places = array_map(static fn (PuzzleToBox $puzzle): PuzzleBoxPlace => new PuzzleBoxPlace(
            puzzleId: $puzzle->puzzleId,
            label: isset($labels[$puzzle->puzzleId]) ? mb_substr($labels[$puzzle->puzzleId], 0, PuzzleBoxItem::LABEL_MAX_LENGTH) : null,
            wholeAsOne: $puzzle->puzzleId === $wholeId,
        ), $puzzles);

        return new PuzzleBoxDraft(
            name: mb_substr(self::sharedName($inside), 0, PuzzleBox::NAME_MAX_LENGTH),
            places: $places,
            puzzlesCount: min(PuzzleBox::MAX_PUZZLES, max(2, PuzzleBoxPlace::countInside($places), self::howMany($puzzles), ...array_values($numbers))),
        );
    }

    /**
     * "Day 7" and "Day 8", "Bag A" and "Bag B", "1 of 4" and "2 of 4" - two puzzles of a box, whatever else they share.
     */
    public static function numberedApart(string $nameA, string $nameB): bool
    {
        $labels = self::labels([new PuzzleToBox('a', $nameA, 0), new PuzzleToBox('b', $nameB, 0)]);

        if (count($labels) !== 2) {
            return false;
        }

        $numbers = self::numbers($labels);

        return $numbers['a'] !== $numbers['b'];
    }

    /**
     * @param list<PuzzleToBox> $puzzles
     * @return array<string, string> By puzzle id
     */
    private static function labels(array $puzzles): array
    {
        $labels = [];

        foreach ($puzzles as $puzzle) {
            $name = trim($puzzle->name);

            if (preg_match(self::OF, $name, $match) === 1 && (int) $match['number'] <= (int) $match['count']) {
                $labels[$puzzle->puzzleId] = $match['number'] . ' of ' . $match['count'];
            } elseif (preg_match(self::NUMBERED, $name, $match) === 1) {
                $labels[$puzzle->puzzleId] = trim(mb_convert_case($match['word'], MB_CASE_TITLE) . ' ' . $match['number']);
            } elseif (preg_match(self::TRAILING, $name, $match) === 1) {
                $labels[$puzzle->puzzleId] = $match['number'];
            }
        }

        // One numbered name among the others is a name ("Wasgij 16"), and so is a number they all share
        return count(array_unique($labels)) >= 2 && count($labels) * 2 >= count($puzzles) ? $labels : [];
    }

    /**
     * @param list<PuzzleToBox> $puzzles
     * @param array<string, string> $labels
     */
    private static function wholeAsOne(array $puzzles, array $labels): null|string
    {
        if (count($puzzles) < 4) {
            return null;
        }

        usort($puzzles, static fn (PuzzleToBox $a, PuzzleToBox $b): int => $b->piecesCount <=> $a->piecesCount);
        [$biggest, $second] = $puzzles;

        // A day or two may be missing in the catalogue, so not the exact sum
        return isset($labels[$biggest->puzzleId]) === false && $biggest->piecesCount >= $second->piecesCount * max(3, (count($puzzles) - 1) * 0.6)
            ? $biggest->puzzleId
            : null;
    }

    /**
     * The longest beginning most of the names share, without what numbers a single puzzle.
     *
     * @param list<PuzzleToBox> $puzzles
     */
    private static function sharedName(array $puzzles): string
    {
        $words = array_map(static fn (PuzzleToBox $puzzle): array => preg_split('/\s+/u', trim($puzzle->name)) ?: [], $puzzles);
        $longest = $words === [] ? 0 : max(array_map(count(...), $words));

        for ($length = $longest; $length > 0; $length--) {
            $beginnings = [];
            $spelled = [];

            foreach ($words as $name) {
                if (count($name) < $length) {
                    continue;
                }

                $beginning = self::withoutEnding(implode(' ', array_slice($name, 0, $length)));
                $key = mb_strtolower($beginning);
                $beginnings[$key] = ($beginnings[$key] ?? 0) + 1;
                $spelled[$key] ??= $beginning;
            }

            arsort($beginnings);
            $key = (string) array_key_first($beginnings);

            if (mb_strlen($key) >= 4 && $beginnings[$key] >= 2 && $beginnings[$key] >= count($puzzles) * 0.6) {
                return $spelled[$key];
            }
        }

        return '';
    }

    private static function withoutEnding(string $name): string
    {
        return trim((string) preg_replace('~(?:[\s:,\-–(#]+(?:' . self::WORDS . ')?)+$~iu', '', $name));
    }

    /**
     * @param list<PuzzleToBox> $puzzles
     */
    private static function howMany(array $puzzles): int
    {
        $most = 0;

        foreach ($puzzles as $puzzle) {
            if (preg_match(self::OF, $puzzle->name, $match) === 1) {
                $most = max($most, (int) $match['count']);
            }

            if (preg_match(self::HOW_MANY, $puzzle->name, $match, PREG_UNMATCHED_AS_NULL) === 1) {
                $most = max($most, (int) ($match[1] ?? $match[2] ?? 0));
            }
        }

        return $most;
    }

    /**
     * @param array<string, string> $labels
     * @return array<string, int>
     */
    private static function numbers(array $labels): array
    {
        // "Part I" is the first part, and the ninth where the others are A, B, C…
        $lettered = array_filter($labels, static fn (string $label): bool => !in_array(PuzzleBoxPlace::letterIn($label), [null, 'I'], true)) !== [];

        return array_map(static fn (string $label): int => self::numberIn($label, $lettered), $labels);
    }

    private static function numberIn(string $label, bool $lettered): int
    {
        if (preg_match('/\d+/', $label, $match) === 1) {
            return (int) $match[0];
        }

        $letter = $lettered ? PuzzleBoxPlace::letterIn($label) : null;

        if ($letter !== null) {
            return PuzzleBoxPlace::numberOfLetter($letter);
        }

        $roman = ['i' => 1, 'v' => 5, 'x' => 10];
        $letters = str_split(strtolower((string) preg_replace('/^.*\s/u', '', $label)));
        $number = 0;

        foreach ($letters as $index => $letter) {
            $value = $roman[$letter] ?? 0;
            $number += $value < ($roman[$letters[$index + 1] ?? ''] ?? 0) ? -$value : $value;
        }

        return $number;
    }
}
