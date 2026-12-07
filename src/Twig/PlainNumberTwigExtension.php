<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Value\PlainNumber;
use SpeedPuzzling\Web\Value\RoundedDownCount;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * `{{ count|plain_number }}` - a number the MySpeedPuzzling way (PlainNumber): "4141", "10000", "1 234 567", never a
 * comma between the thousands. Use it instead of `format_number` for counts, XP, AP, ranks and totals.
 * `{{ count|rounded_down }}+` - a big number as a round floor in the locale's writing (RoundedDownCount): "12,500+" in
 * English for 12888, like the store listings; `|locale_number` = an exact count in that writing, for a number beside it.
 */
final class PlainNumberTwigExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('locale_number', static fn (null|int|string $number): string => RoundedDownCount::inLocale(is_numeric($number) ? (int) $number : 0)),
            new TwigFilter('rounded_down', static fn (null|int|string $number): string => RoundedDownCount::format(is_numeric($number) ? (int) $number : 0)),
            new TwigFilter('plain_number', static fn (null|int|float|string $number, null|int $decimals = null): string => PlainNumber::format(is_numeric($number) ? $number + 0 : 0, null, $decimals)),
        ];
    }
}
