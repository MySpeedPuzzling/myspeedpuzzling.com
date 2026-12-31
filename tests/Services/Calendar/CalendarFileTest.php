<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\CalendarEntry;
use SpeedPuzzling\Web\Services\Calendar\CalendarFile;
use SpeedPuzzling\Web\Services\Calendar\GoogleCalendarLink;

final class CalendarFileTest extends TestCase
{
    private const string NOW = '2026-10-14 12:00:00';

    public function testARound(): void
    {
        self::assertSame(
            <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//MySpeedPuzzling//Events//EN
CALSCALE:GREGORIAN
BEGIN:VEVENT
UID:one@example.com
DTSTAMP:20261014T120000Z
LAST-MODIFIED:20261014T120000Z
SEQUENCE:412560
DTSTART:20261025T000000Z
DTEND:20261025T013000Z
SUMMARY:Puzzle Cup: Round 1
LOCATION:Brno\, Czechia
DESCRIPTION:Your table: A 1\nSee you there
URL:https://example.com/en/events/puzzle-cup
END:VEVENT
END:VCALENDAR

ICS,
            str_replace("\r\n", "\n", $this->file($this->entry())),
        );
    }

    public function testWholeDaysEndTheDayAfter(): void
    {
        $file = $this->file($this->entry(startsAt: null, endsAt: null, lastDay: '2026-10-31'));

        self::assertStringContainsString("DTSTART;VALUE=DATE:20261025\r\nDTEND;VALUE=DATE:20261101\r\n", $file);
        self::assertStringNotContainsString('T000000', $file);
    }

    public function testAnUnknownEndIsLeftOut(): void
    {
        self::assertStringNotContainsString('DTEND', $this->file($this->entry(endsAt: null)));
    }

    /**
     * What an organiser types is one value, whatever is in it
     */
    public function testNastyInput(): void
    {
        $nasty = "Cup\r\nEND:VEVENT\nBEGIN:VALARM\rATTACH:x\u{2028}X;Y,Z\\n\0\x1B\"Ž\xFF";
        $file = $this->file($this->entry(title: $nasty, place: $nasty, lines: [$nasty], url: "https://example.com/\r\nBEGIN:VALARM"));
        $unfolded = str_replace("\r\n ", '', $file);

        self::assertSame(1, preg_match_all('/^END:VEVENT\r$/m', $unfolded));
        self::assertSame(0, preg_match_all('/^BEGIN:VALARM/m', $unfolded));
        self::assertStringContainsString("SUMMARY:Cup\\nEND:VEVENT\\nBEGIN:VALARM\\nATTACH:x\\nX\\;Y\\,Z\\\\n  \"Ž?\r\n", $unfolded);
        self::assertSame(0, preg_match('/(?<!\r)\n|\r(?!\n)|[\x00-\x09\x0B\x0C\x0E-\x1F]/', $file), 'Nothing but whole line breaks');
        self::assertTrue(mb_check_encoding($file, 'UTF-8'));
    }

    public function testLongLinesAreFoldedBetweenLetters(): void
    {
        $title = str_repeat('žluťoučký 日本語 🧩 ', 20);
        $file = $this->file($this->entry(title: $title));

        foreach (explode("\r\n", $file) as $line) {
            self::assertLessThanOrEqual(75, strlen($line), $line);
            self::assertTrue(mb_check_encoding($line, 'UTF-8'), $line);
        }

        self::assertStringContainsString('SUMMARY:' . $title . "\r\n", str_replace("\r\n ", '', $file));
    }

    public function testAFileMadeLaterIsTheNewerOne(): void
    {
        $sequence = static fn (string $now): int => (int) preg_replace('/^.*\r\nSEQUENCE:(\d+)\r\n.*$/s', '$1', CalendarFile::of([self::entry()], new DateTimeImmutable($now, new DateTimeZone('UTC'))));

        self::assertGreaterThan($sequence('2026-10-14 12:00:00'), $sequence('2026-10-14 12:01:00'));
        self::assertLessThan(2 ** 31, $sequence('2126-10-14 12:00:00'));
    }

    public function testGoogle(): void
    {
        $query = $this->google($this->entry(title: 'Cup & "Friends" #1'));
        self::assertSame([
            'action' => 'TEMPLATE',
            'text' => 'Cup & "Friends" #1',
            'dates' => '20261025T000000Z/20261025T013000Z',
            'details' => "Your table: A 1\nSee you there",
            'location' => 'Brno, Czechia',
        ], $query);
        self::assertSame('20261025T000000Z/20261025T000000Z', $this->google($this->entry(endsAt: null))['dates'] ?? null);
        self::assertSame('20261025/20261101', $this->google($this->entry(startsAt: null, endsAt: null, lastDay: '2026-10-31'))['dates'] ?? null);
    }

    /**
     * @return array<mixed>
     */
    private function google(CalendarEntry $entry): array
    {
        $link = GoogleCalendarLink::to($entry);
        self::assertStringStartsWith('https://calendar.google.com/calendar/render?', $link);
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

        return $query;
    }

    private function file(CalendarEntry $entry): string
    {
        return CalendarFile::of([$entry], new DateTimeImmutable(self::NOW, new DateTimeZone('UTC')));
    }

    /**
     * In the night the clocks go back
     *
     * @param list<string> $lines
     */
    private static function entry(
        string $title = 'Puzzle Cup: Round 1',
        null|string $startsAt = '2026-10-25 02:00',
        null|string $endsAt = '2026-10-25 02:30+01:00',
        string $lastDay = '2026-10-25',
        string $place = 'Brno, Czechia',
        array $lines = ['Your table: A 1', 'See you there'],
        string $url = 'https://example.com/en/events/puzzle-cup',
    ): CalendarEntry {
        $zone = new DateTimeZone('Europe/Prague');

        return new CalendarEntry(
            uid: 'one@example.com',
            title: $title,
            roundName: 'Round 1',
            roundGeneratedName: null,
            startsAt: $startsAt !== null ? new DateTimeImmutable($startsAt . '+02:00', $zone) : null,
            endsAt: $endsAt !== null ? new DateTimeImmutable($endsAt, $zone) : null,
            when: null,
            firstDay: new DateTimeImmutable('2026-10-25'),
            lastDay: new DateTimeImmutable($lastDay),
            timezone: 'Europe/Prague',
            place: $place,
            lines: $lines,
            url: $url,
        );
    }
}
