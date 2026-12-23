<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A typed puzzle search word by word (docs/features/puzzle-names/README.md "Word by word"): "summer time 500",
 * "trefl summer time", "summer time 37533" name a puzzle by more than its name. None for a search of one word, which
 * the whole-text patterns of PuzzleSearchQuery cover - unless it is a piece count with its unit ("500pcs").
 */
readonly final class PuzzleSearchWords
{
    /**
     * Longer texts are searched as a whole only - each word costs a look through the brands and artists.
     */
    public const int MAX_WORDS = 8;

    /**
     * "pieces" as people write it after the number, folded: en, cs, de, es, fr, ja. While it is typed, the last word
     * may be only the start of one ("castorland 500 pie").
     */
    private const array PIECES_UNITS = [
        'pieces', 'piece', 'pcs', 'pc', 'p',
        'dilku', 'dilky', 'dilek', 'dilu', 'ks',
        'teile', 'teilen', 'teilig', 'teiliges', 'tlg',
        'piezas', 'pieza', 'pzs', 'pz',
        'ピース',
    ];

    private function __construct(
        /** @var list<PuzzleSearchWord> */
        public array $words,
        /**
         * How much of the text a name holds in one piece, the longest stretch of words first - for the order only.
         *
         * @var list<PuzzleSearchStretch>
         */
        public array $stretches,
    ) {
    }

    public static function fromFolded(string $folded): null|self
    {
        // "1,000" and "1.000" are one number; a comma, slash or bracket otherwise separates words ("trefl,500")
        $text = preg_replace('/(?<![\p{L}\p{N}.,])([0-9]{1,2})[.,]([0-9]{3})(?![\p{L}\p{N}])/u', '$1$2', $folded) ?? '';
        $texts = [];

        foreach (preg_split('/[ ,;\/|()\[\]]+/u', $text) ?: [] as $word) {
            $word = preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}\p{M}]+$/u', '', $word) ?? '';

            if ($word !== '') {
                $texts[] = $word;
            }
        }

        $last = count($texts) - 1;
        $words = [];

        for ($index = 0; $index <= $last; $index++) {
            if (preg_match('/^([1-9][0-9]{0,4})(\D+)$/u', $texts[$index], $matches) === 1 && in_array($matches[2], self::PIECES_UNITS, true)) {
                $words[] = PuzzleSearchWord::pieces($matches[1]);

                continue;
            }

            if (
                $index < $last
                && preg_match('/^[1-9][0-9]{0,4}$/', $texts[$index]) === 1
                && self::isPiecesUnit($texts[$index + 1], stillTyped: $index + 1 === $last)
            ) {
                $words[] = PuzzleSearchWord::pieces($texts[$index]);
                $index++;

                continue;
            }

            $words[] = PuzzleSearchWord::of($texts[$index], isLast: $index === $last);
        }

        $isPiecesAlone = count($words) === 1 && $words[0]->names === [];

        if (count($words) > self::MAX_WORDS || (count($words) < 2 && $isPiecesAlone === false)) {
            return null;
        }

        return new self($words, self::stretches(array_map(static fn (PuzzleSearchWord $word): string => $word->text, $words)));
    }

    private static function isPiecesUnit(string $word, bool $stillTyped): bool
    {
        foreach (self::PIECES_UNITS as $unit) {
            if ($word === $unit || ($stillTyped && str_starts_with($unit, $word))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $texts
     * @return list<PuzzleSearchStretch>
     */
    private static function stretches(array $texts): array
    {
        $stretches = [];

        for ($length = count($texts) - 1; $length > 0; $length--) {
            $phrases = [];

            for ($start = 0; $start + $length <= count($texts); $start++) {
                $phrases[] = implode(' ', array_slice($texts, $start, $length));
            }

            $stretches[] = PuzzleSearchStretch::anyOf($length, array_values(array_unique($phrases)));
        }

        return $stretches;
    }
}
