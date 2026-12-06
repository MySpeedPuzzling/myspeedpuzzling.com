<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Normalizer;
use SpeedPuzzling\Web\Value\SearchText;

/**
 * Marks the searched text in a text. The Twig function `highlight()` is registered as HTML-safe, so everything it
 * returns is escaped here - the matches and the text around them (player and puzzle names are user input).
 *
 * Both sides are compared as the search compares them, through SearchText::fold() (case, accents, ß → ss and
 * apostrophes ignored: "Cats got" marks "Cat's Got", "Cat's" marks "Cats"). The text is folded one character
 * (grapheme cluster) at a time with a map back to the original, so the marks land on the characters as written.
 *
 * The whole query is marked first wherever the text holds it - the puzzle search finds a name holding the typed text
 * as one piece, so "cats g" marks "Cats G" and not every "g" of the name. Then the whole query with the punctuation
 * of either side spaced or dropped, as the search finds it ("spiderman" marks "Spider-Man"). Only a text without the
 * whole query in any of these ways (found
 * by another name, a code, or word by word like players and events) gets each typed word marked: a word of three
 * characters and more wherever it is, a shorter one only where a word of the text starts with it.
 */
readonly final class SearchHighlighter
{
    private const int SHORT_WORD = 3;

    public function highlight(null|string|int $text, null|string $query): string
    {
        $text = trim((string) $text);
        $folded = SearchText::fold((string) $query);

        if ($text === '' || $folded === '') {
            return self::escape($text);
        }

        // Grapheme clusters, not code points: a mark folded without its letter would be dropped (Thai, Devanagari)
        preg_match_all('/\X/u', Normalizer::normalize($text, Normalizer::FORM_C) ?: $text, $graphemes);
        $characters = $graphemes[0];
        [$foldedText, $map] = self::foldWithMap($characters);

        $spans = self::occurrences($foldedText, $folded, wordStartsOnly: false);

        if ($spans === []) {
            [$spans, $map] = self::punctuationOccurrences($foldedText, $map, $folded);
        }

        if ($spans === []) {
            foreach (array_unique(explode(' ', $folded)) as $word) {
                $spans = [...$spans, ...self::occurrences($foldedText, $word, wordStartsOnly: mb_strlen($word) < self::SHORT_WORD)];
            }
        }

        if ($spans === []) {
            return self::escape($text);
        }

        $result = '';
        $position = 0;

        foreach (self::merge($spans) as [$start, $end]) {
            // Folded positions → the original characters they came from (a ß folds to two, an apostrophe to none)
            $from = $map[$start];
            $to = $map[$end - 1] + 1;

            if ($from < $position) {
                $from = $position;
            }

            if ($to <= $from) {
                continue;
            }

            $result .= self::escape(implode('', array_slice($characters, $position, $from - $position)));
            $result .= '<span class="search-highlight">' . self::escape(implode('', array_slice($characters, $from, $to - $from))) . '</span>';
            $position = $to;
        }

        return $result . self::escape(implode('', array_slice($characters, $position)));
    }

    /**
     * The text folded like SearchText::fold(), one character at a time: the folded text as a list of characters and,
     * for each of them, the index of the original character it came from.
     *
     * @param list<string> $characters
     * @return array{list<string>, list<int>}
     */
    private static function foldWithMap(array $characters): array
    {
        $folded = [];
        $map = [];

        foreach ($characters as $index => $character) {
            if (preg_match('/^[\s\p{Z}]$/u', $character) === 1) {
                // One space for a run of whitespace, as the fold collapses it
                if ($folded !== [] && $folded[array_key_last($folded)] !== ' ') {
                    $folded[] = ' ';
                    $map[] = $index;
                }

                continue;
            }

            foreach (mb_str_split(SearchText::fold($character)) as $foldedCharacter) {
                $folded[] = $foldedCharacter;
                $map[] = $index;
            }
        }

        return [$folded, $map];
    }

    /**
     * The whole query found in the folded text once its punctuation is spaced or dropped
     * (SearchText::punctuationVariants() - the search's punctuation key), the query also tried without its own:
     * the spans and the map of the variant they are in, back to the original characters.
     *
     * @param list<string> $folded
     * @param list<int> $map
     * @return array{list<array{int, int}>, list<int>}
     */
    private static function punctuationOccurrences(array $folded, array $map, string $query): array
    {
        $queries = [$query, ...SearchText::punctuationVariants($query)];

        foreach (['spaced', 'dropped'] as $way) {
            $variant = [];
            $variantMap = [];

            foreach ($folded as $position => $character) {
                $isPunctuation = preg_match('/^[^\p{L}\p{N}\p{M} ]+$/u', $character) === 1;

                if ($isPunctuation && $way === 'dropped') {
                    continue;
                }

                $character = $isPunctuation ? ' ' : $character;

                if ($character === ' ' && ($variant === [] || $variant[array_key_last($variant)] === ' ')) {
                    continue;
                }

                $variant[] = $character;
                $variantMap[] = $map[$position];
            }

            foreach ($queries as $candidate) {
                $spans = self::occurrences($variant, $candidate, wordStartsOnly: false);

                if ($spans !== []) {
                    return [$spans, $variantMap];
                }
            }
        }

        return [[], $map];
    }

    /**
     * @param list<string> $haystack
     * @return list<array{int, int}> [start, end) in the folded text
     */
    private static function occurrences(array $haystack, string $needle, bool $wordStartsOnly): array
    {
        $needle = mb_str_split($needle);
        $length = count($needle);
        $spans = [];

        if ($length === 0) {
            return [];
        }

        for ($start = 0; $start + $length <= count($haystack); $start++) {
            if (array_slice($haystack, $start, $length) !== $needle) {
                continue;
            }

            if ($wordStartsOnly && $start > 0 && preg_match('/^[\p{L}\p{N}]$/u', $haystack[$start - 1]) === 1) {
                continue;
            }

            $spans[] = [$start, $start + $length];
        }

        return $spans;
    }

    /**
     * Overlapping or touching spans as one, in order.
     *
     * @param list<array{int, int}> $spans
     * @return list<array{int, int}>
     */
    private static function merge(array $spans): array
    {
        usort($spans, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];

        foreach ($spans as $span) {
            $last = array_key_last($merged);

            if ($last !== null && $span[0] <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $span[1]);
            } else {
                $merged[] = $span;
            }
        }

        return $merged;
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
