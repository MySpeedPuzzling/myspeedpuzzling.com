<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The brand code a barcode carries (docs/features/barcode-scanner/missed-scan-suggestions.md): many brands build their
 * EAN from their own GS1 prefix + their article number + the check digit, so a scanned code the catalogue does not
 * know still names the puzzle - a puzzle of that brand without an EAN whose brand code is that number.
 *
 * Only exact rules, each measured on production (2026-12-07) against the puzzles that hold both codes - the share of
 * those whose stored EAN the rule gives back: Ravensburger 97 %, Trefl 97 %, Clementoni 95 %, Schmidt 94 %, Jumbo
 * (5-digit codes) 93 %, Gibsons 98 %, Educa 97 %, Cobble Hill 96 %, Heye 99 %, Eurographics 92 %, Enjoy 98 %, Dino 95 %,
 * Castorland 75 %, Bluebird 96 % (its "70315-P" codes too). Brands whose codes are not in their EAN (White Mountain, Jumbo's 10-digit codes) have no rule.
 */
readonly final class BrandCodeInEan
{
    /** Prefix + 5-digit article + check digit: Trefl 10556 ↔ 5900511 10556 8 */
    private const string FIVE = 'five';

    /** Ravensburger since 2021: 4005555 + the last 5 digits of the 8-digit article 120xxxxx + check digit */
    private const string RAVENSBURGER_120 = 'ravensburger_120';

    /** Prefix + a 6-digit article that already ends with the check digit: Castorland C-104116-2 ↔ 5904438 104116 */
    private const string SIX_WITH_CHECK = 'six_with_check';

    /** Eurographics (UPC-A): 628136 6 + the last 4 digits of the article 6000-xxxx + check digit */
    private const string EUROGRAPHICS = 'eurographics';

    /** The prefixes of 12-digit UPC-A codes (scanned as an EAN-13 with a leading 0) */
    private const array UPC_PREFIXES = ['625012', '6281366'];

    /**
     * GS1 prefix (without leading zeros) => rule. No prefix starts another, so the order does not matter.
     */
    private const array RULES = [
        '4005556' => self::FIVE, // Ravensburger
        '4005555' => self::RAVENSBURGER_120, // Ravensburger
        '5900511' => self::FIVE, // Trefl
        '8005125' => self::FIVE, // Clementoni
        '4001504' => self::FIVE, // Schmidt
        '8412668' => self::FIVE, // Educa
        '4001689' => self::FIVE, // Heye
        '8710126' => self::FIVE, // Jumbo (5-digit codes)
        '5012269' => self::FIVE, // Gibsons
        '5949194' => self::FIVE, // Enjoy
        '3663384' => self::FIVE, // Bluebird (Grafika shares the prefix, but has no EAN prefix of its own in the catalogue)
        '625012' => self::FIVE, // Cobble Hill (UPC-A)
        '6281366' => self::EUROGRAPHICS, // Eurographics (UPC-A)
        '5904438' => self::SIX_WITH_CHECK, // Castorland
        '8590878' => self::SIX_WITH_CHECK, // Dino
    ];

    private function __construct(
        /** The scanned code's digits without leading zeros */
        public string $digits,
        public string $prefix,
        private string $rule,
        /** The digits of the code the article number sits in: 5 (FIVE, RAVENSBURGER_120), 6 or 4 */
        private string $article,
    ) {
    }

    /**
     * Null for a code that is no valid barcode, or whose brand builds its barcode another way.
     */
    public static function fromScannedCode(string $code): null|self
    {
        $ean = Ean::tryFrom($code);

        if ($ean === null) {
            return null;
        }

        // Without leading zeros: a UPC-A arrives as an EAN-13 starting with 0, Cobble Hill 625012801072 as 0625012801072
        $digits = $ean->normalized();

        foreach (self::RULES as $prefix => $rule) {
            // PHP turns the numeric keys into integers
            $prefix = (string) $prefix;

            if (str_starts_with($digits, $prefix) === false) {
                continue;
            }

            $prefixLength = strlen($prefix);
            // EAN-13 for the 7-digit prefixes, UPC-A (12 digits) for the 6-digit Cobble Hill and Eurographics' 6281366
            $expectedLength = in_array($prefix, self::UPC_PREFIXES, true) ? 12 : 13;

            if (strlen($digits) !== $expectedLength) {
                return null;
            }

            $article = match ($rule) {
                self::SIX_WITH_CHECK => substr($digits, $prefixLength, 6),
                self::EUROGRAPHICS => substr($digits, $prefixLength, 4),
                default => substr($digits, $prefixLength, 5),
            };

            return new self($digits, $prefix, $rule, $article);
        }

        return null;
    }

    /**
     * Digits every stored code matching this barcode contains in a row - a cheap filter on the code search key before
     * matches() decides.
     */
    public function searchFragment(): string
    {
        return substr($this->article, -4);
    }

    /**
     * Is a stored brand code (one token of the code field, as typed) the article number this barcode carries? Every
     * form players store it in counts: with or without the check digit after it, with or without leading zeros, with
     * the brand's letters ("ENJOY-1738", "C-104116-2", "DI532984", "6000-0846").
     */
    public function matches(string $storedCode): bool
    {
        $digits = preg_replace('/\D+/', '', $storedCode) ?? '';

        if ($digits === '') {
            return false;
        }

        return match ($this->rule) {
            self::FIVE => $this->matchesFive($digits),
            self::RAVENSBURGER_120 => $digits === '120' . $this->article || $digits === '120' . $this->article . $this->checkDigit(),
            self::SIX_WITH_CHECK => str_pad($digits, 6, '0', STR_PAD_LEFT) === $this->article
                // Castorland's variant suffix: C-104116-2
                || (strlen($digits) === 7 && str_starts_with($digits, $this->article)),
            self::EUROGRAPHICS => $digits === '6000' . $this->article,
            default => false,
        };
    }

    private function matchesFive(string $digits): bool
    {
        if ($digits === $this->article || $digits === $this->article . $this->checkDigit()) {
            return true;
        }

        // The leading zero left out (Jumbo 1544 for 01544, Enjoy 1738 for 01738) - exactly 4 digits, so a shorter
        // number that merely ends alike is never taken
        return strlen($digits) === 4 && $this->article === '0' . $digits;
    }

    /**
     * The check digit of an EAN built from this article - what players glue after the code ("12 002 028 8").
     */
    private function checkDigit(): string
    {
        $body = match ($this->rule) {
            self::RAVENSBURGER_120 => '4005555' . $this->article,
            default => $this->prefix . $this->article,
        };

        $sum = 0;
        $weight = 3;

        for ($i = strlen($body) - 1; $i >= 0; $i--) {
            $sum += (int) $body[$i] * $weight;
            $weight = $weight === 3 ? 1 : 3;
        }

        return (string) ((10 - $sum % 10) % 10);
    }
}
