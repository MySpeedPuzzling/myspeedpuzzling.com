<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\DataImport;

/**
 * A brand as a spreadsheet writes it, reduced to what two spellings of one brand share
 * (docs/features/data-import/README.md "Brands", "Keys, exactly").
 */
final readonly class ImportBrandText
{
    /**
     * Folded (the keys' frozen fold, ImportKeyFold v1), letters and digits only: "Master Pieces", "MasterPieces" and
     * "master-pieces" are "masterpieces", "Schmidt Spiele®" is "schmidtspiele". Empty for a text without a letter or
     * a digit. It is a part of every puzzle key - it changes only together with the key's version.
     */
    public static function lettersAndDigits(null|string $brand): string
    {
        return $brand === null ? '' : ImportKeyFold::lettersAndDigitsV1($brand);
    }

    /** Words a brand's name ends in that people leave out */
    private const array ENDINGS = ['puzzles', 'puzzle', 'games', 'game', 'company', 'co', 'inc', 'ltd', 'llc', 'gmbh'];
    /** A shorter rest says too little ("MB Puzzle") */
    private const int MIN_CORE = 4;

    /**
     * The name without those words and a leading "The", as lettersAndDigits(): "New York Puzzle Co." is "newyork".
     * Never part of a key - for finding the brand only (ImportBrandResolver). Empty when too little is left.
     */
    public static function core(string $brand): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($brand), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($words) > 1 && $words[0] === 'the') {
            array_shift($words);
        }

        while (count($words) > 1 && in_array($words[array_key_last($words)], self::ENDINGS, true)) {
            array_pop($words);
        }

        $core = self::lettersAndDigits(implode(' ', $words));

        return mb_strlen($core) < self::MIN_CORE ? '' : $core;
    }

    /**
     * The cores a catalogue brand is found by: of its name, and of each of two names written with a slash
     * ("3D-JP / Pintoo").
     *
     * @return list<string>
     */
    public static function cores(string $brand): array
    {
        $cores = array_map(self::core(...), [$brand, ...(preg_split('~\s/\s~', $brand) ?: [])]);

        return array_values(array_unique(array_filter($cores, static fn (string $core): bool => $core !== '')));
    }
}
