<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\Calendar\GoogleCalendarLink;
use SpeedPuzzling\Web\Services\OrganizerMoment;
use SpeedPuzzling\Web\Services\RoundWeekOf;
use SpeedPuzzling\Web\Results\EventRound;
use SpeedPuzzling\Web\Services\ZonedDateTimeFormatter;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `zoned_datetime(moment, timezone, assumed = false)` and `timezone_name(timezone, assumed = false)` - see
 * ZonedDateTimeFormatter (`assumed`: the read model's `timezoneAssumed`, RoundTimezone::isAssumed()).
 * `organizer_moment(moment, timezone, assumed = false, timeKnown = true)` - the same moment on an organiser page
 * (OrganizerMoment), `dayKnown = false` = its week.
 * `week_of(moment, timezone, skeleton = 'yMMMd', inline = false)` - "Week of 18 Jan 2027": a round whose day is not known
 * yet (RoundWeekOf); `week_first_day(moment, timezone, skeleton)` - its first day alone, for a sentence of its own.
 * `rounds_zone(rounds)` - the time zone an organiser's list of rounds says once above itself (event_manage/_zone_help.html.twig).
 */
final class ZonedDateTimeTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly ZonedDateTimeFormatter $formatter,
        private readonly OrganizerMoment $organizerMoment,
        private readonly RoundWeekOf $weekOf,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('zoned_datetime', $this->formatter->format(...)),
            new TwigFunction('organizer_moment', $this->organizerMoment->format(...)),
            new TwigFunction('week_of', $this->weekOf->format(...)),
            new TwigFunction('week_first_day', $this->weekOf->firstDay(...)),
            new TwigFunction('timezone_name', $this->formatter->timezoneName(...)),
            new TwigFunction('rounds_zone', $this->roundsZone(...)),
            new TwigFunction('google_calendar_link', GoogleCalendarLink::to(...)),
        ];
    }

    /**
     * The zone most of the rounds are in, of two as frequent the earlier round's: only a round in another one names it
     *
     * @param array<EventRound> $rounds by start
     *
     * @return null|array{name: string, everywhere: bool} null: no round has a known time
     */
    public function roundsZone(array $rounds): null|array
    {
        $names = [];

        foreach ($rounds as $round) {
            if ($round->time !== null) {
                $name = $this->formatter->timezoneName($round->round->timezone, $round->round->timezoneAssumed);
                $names[$name] = ($names[$name] ?? 0) + 1;
            }
        }

        return $names === [] ? null : ['name' => (string) array_search(max($names), $names, true), 'everywhere' => count($names) === 1];
    }
}
