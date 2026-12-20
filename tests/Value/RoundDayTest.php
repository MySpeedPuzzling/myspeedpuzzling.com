<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\RoundDay;

/**
 * A round whose day is not known yet may start as late as the last day of its week at its time (RoundDay) - one rule in
 * PHP and SQL; a known day is its start.
 */
final class RoundDayTest extends TestCase
{
    public function testTheLatestStartIsTheLastDayOfItsWeekAtItsTime(): void
    {
        $startsAt = new DateTimeImmutable('2027-01-19 01:00:00 UTC');

        self::assertSame('2027-01-19 01:00', RoundDay::latestStart($startsAt, true)->format('Y-m-d H:i'));
        self::assertSame('2027-01-25 01:00', RoundDay::latestStart($startsAt, false)->format('Y-m-d H:i'));
        self::assertSame("(CASE WHEN cr.day_known THEN cr.starts_at ELSE cr.starts_at + interval '144 hours' END)", RoundDay::sqlLatestStart('cr'));
    }
}
