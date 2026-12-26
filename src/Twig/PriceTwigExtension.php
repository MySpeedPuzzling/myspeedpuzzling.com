<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Value\PlainNumber;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * `{{ sale.price|price_in(sale.currency) }}` - what a sale cost, "20 EUR" (never broken between the two), a bare "20" while no
 * currency is known. The currency may be a player's own words: a plain string, so Twig escapes it as any other.
 */
final class PriceTwigExtension extends AbstractExtension
{
    private const string NO_BREAK_SPACE = "\u{00A0}";

    public function getFilters(): array
    {
        return [
            new TwigFilter('price_in', self::price(...)),
        ];
    }

    private static function price(int|float $price, null|string $currency): string
    {
        $number = PlainNumber::format($price, null, floor($price) === (float) $price ? 0 : 2);

        return $currency === null || $currency === '' ? $number : $number . self::NO_BREAK_SPACE . $currency;
    }
}
