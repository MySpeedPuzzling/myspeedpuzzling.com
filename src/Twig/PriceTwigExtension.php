<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Value\PriceText;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * The one way a template writes a price (PriceText):
 * `{{ sale.price|price_in(sale.currency) }}` = "€1200" (never broken between the two), a bare "1200" while no currency is
 * known. The currency may be a player's own words: a plain string, so Twig escapes it as any other.
 */
final class PriceTwigExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('price_in', self::price(...)),
        ];
    }

    private static function price(int|float $price, null|string $currency): string
    {
        return PriceText::of($price, $currency);
    }
}
