<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Calendar;

use SpeedPuzzling\Web\Results\CalendarEntry;

/**
 * Google's own "new event" page, filled in: Android and Google in a computer's browser take no file with one tap. One entry a
 * link - Google knows no other way.
 */
final class GoogleCalendarLink
{
    public static function to(CalendarEntry $entry): string
    {
        $dates = $entry->startsAt !== null
            // An end has to be there
            ? CalendarFile::moment($entry->startsAt) . '/' . CalendarFile::moment($entry->endsAt ?? $entry->startsAt)
            : $entry->firstDay->format('Ymd') . '/' . $entry->lastDay->modify('+1 day')->format('Ymd');

        return 'https://calendar.google.com/calendar/render?' . http_build_query([
            'action' => 'TEMPLATE',
            'text' => $entry->title,
            'dates' => $dates,
            'details' => implode("\n", $entry->lines),
            ...($entry->place !== null ? ['location' => $entry->place] : []),
        ], encoding_type: PHP_QUERY_RFC3986);
    }
}
