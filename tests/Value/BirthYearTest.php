<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\BirthYear;

final class BirthYearTest extends TestCase
{
    public function testTheNewestYearMovesOnEveryNewYear(): void
    {
        self::assertSame(2013, BirthYear::newest(new DateTimeImmutable('2026-12-31 23:59:59')));
        self::assertSame(2014, BirthYear::newest(new DateTimeImmutable('2027-01-01 00:00:00')));
    }

    public function testTheChoicesRunNewestFirstDownToTheOldest(): void
    {
        $choices = BirthYear::choices(new DateTimeImmutable('2026-06-01'));

        self::assertSame(2013, $choices[0]);
        self::assertSame(1920, $choices[array_key_last($choices)]);
        self::assertCount(2013 - 1920 + 1, $choices);
    }

    public function testAllowedYears(): void
    {
        $now = new DateTimeImmutable('2026-06-01');

        self::assertTrue(BirthYear::isAllowed(2013, $now));
        self::assertTrue(BirthYear::isAllowed(1920, $now));
        self::assertFalse(BirthYear::isAllowed(2014, $now));
        self::assertFalse(BirthYear::isAllowed(1919, $now));
    }
}
