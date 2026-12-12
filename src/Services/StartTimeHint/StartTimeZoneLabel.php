<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StartTimeHint;

use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;

/**
 * The zone a round's start is typed in, as the help under the start time names it: the zone's localised generic name -
 * the one the events pages show (EventsPageDates::zoneName(), "Eastern Time") - and its city, "Eastern Time (Toronto)",
 * so an organiser in Canada sees it is her clock. A zone only assumed (no country on the event: RoundTimezone::FALLBACK,
 * RoundTimezone::isAssumed()) is named without the city - "Prague" would say the event is there. A zone without a name
 * of its own in ICU ("GMT", an offset, the zone id) is its city alone, a name with brackets of its own is the name alone.
 *
 * The browser's twin (a zone chosen on the page) is zoneLabelOf() in assets/start_time_hint.js.
 */
final readonly class StartTimeZoneLabel
{
    public function __construct(
        private EventsPageDates $eventsPageDates,
    ) {
    }

    public function of(string $zone, bool $assumed = false): string
    {
        $city = self::city($zone);
        $name = $this->eventsPageDates->zoneName($zone);

        if ($name === str_replace('_', ' ', $zone) || preg_match('/^(GMT|UTC)([+\-−]|$)/u', $name) === 1) {
            return $city;
        }

        // A name with its own brackets ("Pacific Time (Canada)" in some ICU versions) stays as it is
        return $assumed || $city === '' || str_contains($name, '(') ? $name : $name . ' (' . $city . ')';
    }

    /**
     * "America/Toronto" → "Toronto", "America/Argentina/Buenos_Aires" → "Buenos Aires"
     */
    public static function city(string $zone): string
    {
        $parts = explode('/', $zone);

        return str_replace('_', ' ', end($parts));
    }
}
