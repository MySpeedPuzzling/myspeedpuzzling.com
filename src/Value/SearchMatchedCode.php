<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The one code of a puzzle a typed search found it by - the puzzle list shows a brand code or EAN only then
 * (docs/features/puzzle-search-filters.md "Codes on the card"). Mirrors what PuzzleSearchQuery matches in the code key
 * (PuzzleSearchKeys::codes()): a whole barcode (leading zeros dropped), a whole brand code (letters and digits only),
 * a brand code typed with the EAN's check digit after it (BrandCodeCheckDigit), or a part of any code from
 * PuzzleSearchQuery::MIN_CODE_PART_LENGTH letters/digits. Whole matches win over parts, brand codes over EANs. When the
 * whole text is no code, each of its words may be one ("summer time 37533" - PuzzleSearchWords).
 *
 * The codes passed in are what the page may show: a puzzle whose picture is secret has none there (PuzzleOverview),
 * like the search never finds it by them.
 */
readonly final class SearchMatchedCode
{
    private function __construct(
        /** The code as the page prints it (BrandCodeList / EanList display()) */
        public string $code,
        public bool $isEan,
        /** The part to mark in $code - the code itself for a whole match */
        public string $marked,
    ) {
    }

    /**
     * @param null|string $brand the puzzle's brand: a code that is nothing but its name ("RAVENSBURGER" as the brand code of
     *     a Ravensburger puzzle) says nothing the brand beside it does not, so it is never the one shown - the brand is
     *     marked instead (SearchMatchedBrand)
     */
    public static function find(null|string $storedEans, null|string $storedBrandCodes, null|string $search, null|string $brand = null): null|self
    {
        $query = PuzzleSearchQuery::fromUserInput($search);

        if ($query->isEmpty()) {
            return null;
        }

        $found = self::findText($storedEans, $storedBrandCodes, $query->folded, $brand);

        foreach ($query->words->words ?? [] as $word) {
            if ($found !== null) {
                break;
            }

            if ($word->mayBeCode()) {
                $found = self::findText($storedEans, $storedBrandCodes, $word->text, $brand);
            }
        }

        return $found;
    }

    private static function findText(null|string $storedEans, null|string $storedBrandCodes, string $folded, null|string $brand): null|self
    {
        $alnum = preg_replace('/[^\p{L}\p{N}]+/u', '', $folded) ?? '';
        $isNumber = preg_match('/^[0-9 .\-]+$/', $folded) === 1;
        $digits = $isNumber ? ltrim(preg_replace('/[^0-9]+/', '', $folded) ?? '', '0') : '';
        $part = $isNumber ? $digits : $alnum;

        if ($alnum === '') {
            return null;
        }

        /** @var list<array{string, bool, list<string>}> $candidates [printed code, is EAN, the lines it is searched by] */
        $candidates = [];

        foreach (BrandCodeList::fromStored($storedBrandCodes)->display() as $code) {
            $candidates[] = [$code, false, [SearchText::code($code)]];
        }

        foreach (EanList::fromStored($storedEans)->display() as $ean) {
            $lines = [SearchText::code($ean)];

            if (preg_match('/^[0-9 .\-]+$/', $ean) === 1) {
                $lines[] = ltrim(preg_replace('/[^0-9]+/', '', $ean) ?? '', '0');
            }

            $candidates[] = [$ean, true, $lines];
        }

        $brandCode = SearchText::code($brand ?? '');

        if ($brandCode !== '') {
            $candidates = array_values(array_filter($candidates, static fn (array $candidate): bool => in_array($brandCode, $candidate[2], true) === false));
        }

        // A whole code: the typed number as a barcode, the typed letters and digits as any code
        foreach ($candidates as [$code, $isEan, $lines]) {
            if (in_array($alnum, $lines, true) || ($isEan && $digits !== '' && in_array($digits, $lines, true))) {
                return new self($code, $isEan, $code);
            }
        }

        // A brand code typed with the check digit of the EAN printed after it on the box
        if (in_array($alnum, BrandCodeCheckDigit::aliases($storedEans, $storedBrandCodes), true)) {
            foreach ($candidates as [$code, $isEan, $lines]) {
                if ($isEan === false && str_starts_with($alnum, $lines[0]) && strlen($alnum) === strlen($lines[0]) + 1) {
                    return new self($code, false, $code);
                }
            }
        }

        if (mb_strlen($part) < PuzzleSearchQuery::MIN_CODE_PART_LENGTH) {
            return null;
        }

        foreach ($candidates as [$code, $isEan, $lines]) {
            foreach ($lines as $line) {
                if (str_contains($line, $part)) {
                    return new self($code, $isEan, $part);
                }
            }
        }

        return null;
    }
}
