<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use DateTimeImmutable;
use SpeedPuzzling\Web\Message\SetUpLeagueWizardPlaces;

/**
 * The league wizard's nights as planned (LeagueWizardPlacesPlanner): the message that creates them, and what the
 * preview shows before it is sent - the season (its weeks, first and last day, the weeks without puzzling, the awards
 * night) and each event with its places' first and last nights in their local time.
 */
final readonly class LeagueWizardPlacesPlan
{
    /**
     * @param list<array{name: string, nights: int, places: list<array{name: string, side: null|string, timezone: string, first: DateTimeImmutable, last: DateTimeImmutable, firstDayKnown: bool, lastDayKnown: bool, nights: int}>}> $events
     * @param list<DateTimeImmutable> $skippedWeeks the first day of each
     */
    public function __construct(
        public SetUpLeagueWizardPlaces $message,
        public array $events,
        public null|DateTimeImmutable $awardsNight,
        public int $weeks,
        public DateTimeImmutable $firstDay,
        public DateTimeImmutable $lastDay,
        public array $skippedWeeks,
    ) {
    }
}
