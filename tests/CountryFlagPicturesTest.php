<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\CountryCode;

/**
 * public/img/flags: the profile's link card draws them and the apps' own bars load them, so a new country needs its file
 * (docs/features/profile-link.md "Ready-made pictures")
 */
final class CountryFlagPicturesTest extends TestCase
{
    public function testEveryCountryHasItsPicture(): void
    {
        $without = array_filter(CountryCode::cases(), static fn (CountryCode $country): bool => !is_file(dirname(__DIR__) . '/public/img/flags/' . strtolower($country->name) . '.png'));

        self::assertSame([], array_column($without, 'name'));
    }
}
