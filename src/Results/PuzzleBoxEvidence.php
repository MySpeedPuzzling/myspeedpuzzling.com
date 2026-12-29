<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionSource;

/**
 * What one puzzle says about coming in a box with others, as it is now (GetPuzzleBoxSuggestions). A card stores what
 * pointed to it, but a puzzle gets another barcode, name or picture later - so the card says only what still holds.
 */
readonly final class PuzzleBoxEvidence
{
    public function __construct(
        public string $eans,
        public bool $nameSaysSo,
        public bool $photoSaysSo,
    ) {
    }

    /**
     * @param list<self> $puzzles All puzzles of the card
     */
    public static function supports(PuzzleBoxSuggestionSource $source, array $puzzles): bool
    {
        return match ($source) {
            PuzzleBoxSuggestionSource::PuzzleNames => array_any($puzzles, static fn (self $puzzle): bool => $puzzle->nameSaysSo),
            PuzzleBoxSuggestionSource::BoxText => array_any($puzzles, static fn (self $puzzle): bool => $puzzle->photoSaysSo),
            PuzzleBoxSuggestionSource::OtherBarcodes => self::eachHasABarcodeOfItsOwn(array_map(static fn (self $puzzle): string => $puzzle->eans, $puzzles)),
            // Somebody said it, or it was left out then: that does not change
            PuzzleBoxSuggestionSource::Player, PuzzleBoxSuggestionSource::DuplicateReport, PuzzleBoxSuggestionSource::LeftOut => true,
        };
    }

    /**
     * One barcode on all of the puzzles, and on each of them another one that none of the others has.
     *
     * @param list<string> $eans The barcodes of each puzzle, as stored: "4005556147366, 4005556174904"
     */
    public static function eachHasABarcodeOfItsOwn(array $eans): bool
    {
        $puzzles = array_map(self::barcodes(...), $eans);
        $carriers = array_count_values(array_merge([], ...$puzzles));

        return in_array(count($puzzles), $carriers, true)
            && array_all($puzzles, static fn (array $barcodes): bool => array_any($barcodes, static fn (string $barcode): bool => $carriers[$barcode] === 1));
    }

    /**
     * @return list<string> Each once; catalogue numbers typed among them are none
     */
    private static function barcodes(string $eans): array
    {
        $codes = array_filter(array_map(trim(...), explode(',', $eans)), static fn (string $code): bool => preg_match('/^[0-9]{7,14}$/', $code) === 1);

        return array_values(array_unique($codes));
    }
}
