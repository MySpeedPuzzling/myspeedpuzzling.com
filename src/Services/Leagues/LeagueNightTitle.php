<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Results\LeagueManage\LeagueNight;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use SpeedPuzzling\Web\Services\RoundWeekOf;

/**
 * A league's night by its full name, for a question or a message about it and read aloud with its buttons: "Maplewood
 * Taproom, Competitive, Wed, 7 Oct, 14:00". Plain text, never HTML - whoever prints it escapes it, once (in a template
 * `league_night_title()`): a place and a division are named by people.
 */
readonly final class LeagueNightTitle
{
    public function __construct(
        private EventsPageDates $eventsPageDates,
        private RoundWeekOf $roundWeekOf,
    ) {
    }

    /**
     * What a page's row calls the night: the place it is played at, else what its name says, else its event
     */
    public static function rowTitle(LeagueNight $night): string
    {
        return $night->place ?: ($night->ownName ?: $night->competitionName);
    }

    /**
     * @param array<string> $divisionNames
     * @param null|string $title what the page calls the night when it is not rowTitle() (a refused save's place)
     */
    public function of(LeagueNight $night, array $divisionNames, null|string $title = null, bool $withTime = true): string
    {
        // A night whose day is not known yet says its week, never a made-up day (_night_when.html.twig says it the same way)
        $when = $night->dayKnown
            ? $this->eventsPageDates->format($night->day, 'MMMEd')
            : $this->roundWeekOf->format($night->startsAt, $night->timezone, 'MMMd', true);

        return implode(', ', array_filter([
            $title ?? self::rowTitle($night),
            implode(' + ', $divisionNames),
            $when,
            $withTime && $night->time !== null ? $this->eventsPageDates->time($night->time->instant, $night->time->zone) : '',
        ], static fn (string $part): bool => $part !== ''));
    }
}
