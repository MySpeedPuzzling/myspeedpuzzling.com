<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Value\CountryCode;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * `{{ code|country_label }}` - a country's name in the page's language from its code ("hk" → "Hong Kong"), the one of
 * CountryCode::localizedName(). Never Twig's own `country_name`, which says "Hong Kong SAR China"
 */
final class CountryLabelTwigExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('country_label', static fn (null|string $code): string => CountryCode::fromCode($code)?->localizedName(\Locale::getDefault()) ?? (string) $code),
        ];
    }
}
