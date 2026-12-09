<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The currency a gift voucher is shown and charged in. Like the membership page: Czech = CZK, everybody else EUR.
 * The checkout passes it explicitly, so the buyer pays exactly the amount the page showed.
 */
enum GiftVoucherCurrency: string
{
    case Eur = 'eur';
    case Czk = 'czk';
    case Usd = 'usd';

    public static function forLocale(null|string $locale): self
    {
        return $locale === 'cs' ? self::Czk : self::Eur;
    }

    public function format(int $minorUnits): string
    {
        $decimals = $minorUnits % 100 === 0 ? 0 : 2;
        $number = number_format($minorUnits / 100, $decimals, '.', ' ');

        return match ($this) {
            self::Czk => $number . ' Kč',
            self::Eur => '€' . $number,
            self::Usd => '$' . $number,
        };
    }
}
