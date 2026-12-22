<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\LiveEventDays;

/**
 * "Your event is live" shows the whole event day, midnight to midnight in the event's own zone
 * (docs/features/live-event-shortcut.md "When")
 */
final class LiveEventDaysTest extends TestCase
{
    /**
     * @return iterable<string, array{LiveEventDays, string, null|string}>
     */
    public static function provideMoments(): iterable
    {
        $toronto = LiveEventDays::ofRoundDays([['zone' => 'America/Toronto', 'day' => '2026-10-14']]);

        // An evening round in Toronto: its day lasts until Toronto's midnight, hours after UTC's
        yield 'Toronto round day, its morning' => [$toronto, '2026-10-14 04:30:00', '2026-10-14'];
        yield 'Toronto round day, 23:30 there (03:30 UTC next day)' => [$toronto, '2026-10-15 03:30:00', '2026-10-14'];
        yield 'Toronto, a minute after its midnight' => [$toronto, '2026-10-15 04:01:00', null];
        yield 'Toronto, the evening before (UTC already says the day)' => [$toronto, '2026-10-14 03:00:00', null];

        // Auckland is ahead: its day starts while UTC still says yesterday
        $auckland = LiveEventDays::ofRoundDays([['zone' => 'Pacific/Auckland', 'day' => '2026-10-15']]);
        yield 'Auckland round day, its first hour (UTC: the day before)' => [$auckland, '2026-10-14 11:30:00', '2026-10-15'];
        yield 'Auckland, an hour before its midnight' => [$auckland, '2026-10-14 10:00:00', null];

        // Rounds on Friday and Sunday: those two days, not the Saturday between
        $weekend = LiveEventDays::ofRoundDays([
            ['zone' => 'Europe/Prague', 'day' => '2026-10-16'],
            ['zone' => 'Europe/Prague', 'day' => '2026-10-18'],
            ['zone' => 'Europe/Prague', 'day' => '2026-10-18'],
        ]);
        yield 'Friday round' => [$weekend, '2026-10-16 08:00:00', '2026-10-16'];
        yield 'Saturday without a round' => [$weekend, '2026-10-17 08:00:00', null];
        yield 'Sunday round' => [$weekend, '2026-10-18 21:59:00', '2026-10-18'];
        yield 'Sunday is over in Prague (22:00 UTC = midnight CEST)' => [$weekend, '2026-10-18 22:00:00', null];

        // Without rounds: every day of the declared span, in the event's zone
        $span = LiveEventDays::ofDeclaredSpan('2026-10-14', '2026-10-16', 'Europe/Prague');
        yield 'declared span, first day' => [$span, '2026-10-13 22:30:00', '2026-10-14'];
        yield 'declared span, middle day' => [$span, '2026-10-15 12:00:00', '2026-10-15'];
        yield 'declared span, the day after' => [$span, '2026-10-16 22:00:00', null];
        yield 'one day, no end' => [LiveEventDays::ofDeclaredSpan('2026-10-14', null, 'UTC'), '2026-10-14 23:59:00', '2026-10-14'];
        yield 'one day, only an end' => [LiveEventDays::ofDeclaredSpan(null, '2026-10-14', 'UTC'), '2026-10-14 00:00:00', '2026-10-14'];
        // A months-long span is ongoing on the events page, never live - and no pill every day
        yield 'a 14-month span' => [LiveEventDays::ofDeclaredSpan('2026-01-01', '2027-02-28', 'UTC'), '2026-10-14 12:00:00', null];
        yield 'exactly 31 days still counts' => [LiveEventDays::ofDeclaredSpan('2026-10-01', '2026-11-01', 'UTC'), '2026-10-14 12:00:00', '2026-10-14'];
        yield 'no dates at all' => [LiveEventDays::ofDeclaredSpan(null, null, 'UTC'), '2026-10-14 12:00:00', null];
        yield 'no rounds with a day' => [LiveEventDays::ofRoundDays([]), '2026-10-14 12:00:00', null];
    }

    #[DataProvider('provideMoments')]
    public function testTheEventDay(LiveEventDays $days, string $utcNow, null|string $expectedDay): void
    {
        self::assertSame($expectedDay, $days->dayOf(new DateTimeImmutable($utcNow, new DateTimeZone('UTC'))));
    }
}
