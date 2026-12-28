<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A change in whole numbers, always with its sign: "+12", "−3", "+0". A real minus sign as everywhere on the site, not
 * the hyphen of `sprintf('%+d')`: it is as wide as the plus and does not look like a dash before the number.
 */
final class SignedNumber
{
    public static function format(int $number): string
    {
        return ($number < 0 ? '−' : '+') . abs($number);
    }
}
