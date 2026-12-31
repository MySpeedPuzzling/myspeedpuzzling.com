<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Results\CalendarEntry;

/**
 * Entries as an iCalendar file (RFC 5545). Times are instants in UTC, so no calendar has to know a time zone; whole days are
 * dates, the same everywhere. Names and places are typed by organisers: nothing of them can begin a line of its own.
 */
final class CalendarFile
{
    public const string CONTENT_TYPE = 'text/calendar; charset=utf-8';

    /** Octets, without the line break (RFC 5545, 3.1) */
    private const int LINE = 75;

    private const string SEQUENCE_FROM = '2026-01-01T00:00:00Z';

    /**
     * @param list<CalendarEntry> $entries
     */
    public static function of(array $entries, DateTimeImmutable $now): string
    {
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//MySpeedPuzzling//Events//EN', 'CALSCALE:GREGORIAN'];
        $stamp = self::moment($now);
        // Nobody keeps how many times a round was changed. A file made later is the newer one: minutes only grow
        $sequence = max(0, intdiv($now->getTimestamp() - new DateTimeImmutable(self::SEQUENCE_FROM)->getTimestamp(), 60));

        foreach ($entries as $entry) {
            array_push($lines, 'BEGIN:VEVENT', 'UID:' . self::text($entry->uid), 'DTSTAMP:' . $stamp, 'LAST-MODIFIED:' . $stamp, 'SEQUENCE:' . $sequence);

            if ($entry->startsAt !== null) {
                $lines[] = 'DTSTART:' . self::moment($entry->startsAt);

                if ($entry->endsAt !== null) {
                    $lines[] = 'DTEND:' . self::moment($entry->endsAt);
                }
            } else {
                $lines[] = 'DTSTART;VALUE=DATE:' . $entry->firstDay->format('Ymd');
                // The first day after it
                $lines[] = 'DTEND;VALUE=DATE:' . $entry->lastDay->modify('+1 day')->format('Ymd');
                // A day somebody can plan around, not one they are busy
                $lines[] = 'TRANSP:TRANSPARENT';
            }

            $lines[] = 'SUMMARY:' . self::text($entry->title);

            if ($entry->place !== null) {
                $lines[] = 'LOCATION:' . self::text($entry->place);
            }

            $lines[] = 'DESCRIPTION:' . self::text(implode("\n", $entry->lines));
            $lines[] = 'URL:' . preg_replace('/[^\x21-\x7E]/', '', $entry->url);
            $lines[] = 'END:VEVENT';
        }

        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::folded(...), $lines)) . "\r\n";
    }

    public static function moment(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    }

    private static function text(string $value): string
    {
        $value = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}", "\u{85}"], "\n", mb_scrub($value, 'UTF-8'));
        $value = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', ' ', $value);

        return strtr($value, ['\\' => '\\\\', ';' => '\\;', ',' => '\\,', "\n" => '\\n']);
    }

    /**
     * Never inside a letter: some calendars show the two halves of one as rubbish
     */
    private static function folded(string $line): string
    {
        $parts = [];
        $room = self::LINE;

        while (strlen($line) > $room) {
            $part = mb_strcut($line, 0, $room, 'UTF-8');
            $parts[] = $part;
            $line = substr($line, strlen($part));
            // The space before a part is the first octet of its line
            $room = self::LINE - 1;
        }

        return implode("\r\n ", [...$parts, $line]);
    }
}
