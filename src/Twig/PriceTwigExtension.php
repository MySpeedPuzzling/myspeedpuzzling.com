<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Value\PriceText;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * The one way a template writes a price (PriceText):
 * `{{ sale.price|price_in(sale.currency) }}` = "1200 EUR" (never broken between the two), a bare "1200" while no currency is
 * known. The currency may be a player's own words: a plain string, so Twig escapes it as any other.
 * `{{ offer.price|price_in(offer.currency, sign: true) }}` = "€1200", for a currency we know.
 */
final class PriceTwigExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('price_in', self::price(...)),
        ];
    }

    private static function price(int|float $price, null|string $currency, bool $sign = false): string
    {
        return $sign && $currency !== null ? PriceText::withSign($price, $currency) : PriceText::of($price, $currency);
    }
}
