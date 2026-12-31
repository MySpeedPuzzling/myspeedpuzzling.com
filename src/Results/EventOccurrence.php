<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageBuilder;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\EditionName;
use SpeedPuzzling\Web\Value\EventLogo;
use SpeedPuzzling\Web\Value\EventOccurrenceStatus;
use SpeedPuzzling\Web\Value\EventTypes;
use SpeedPuzzling\Web\Value\OccurrenceDates;
use SpeedPuzzling\Web\Value\OccurrenceRound;
use SpeedPuzzling\Web\Value\OccurrenceSession;
use SpeedPuzzling\Web\Value\RegistrationAvailability;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * One dated (or not yet dated) occurrence on the events page: a one-time event or an edition of a series
 * (docs/features/events-page/README.md), or one session of one when its rounds fall on separate days (`session`). Dates
 * are date-only values at 00:00 UTC (OccurrenceDates).
 */
readonly final class EventOccurrence
{
    /**
     * @param list<OccurrenceRound> $rounds
     */
    public function __construct(
        public string $competitionId,
        public string $name,
        public null|string $slug,
        public null|string $logo = null,
        public null|string $seriesId = null,
        public null|string $seriesName = null,
        public null|string $seriesSlug = null,
        public null|string $location = null,
        public null|CountryCode $countryCode = null,
        public bool $isOnline = false,
        public null|DateTimeImmutable $startDate = null,
        public null|DateTimeImmutable $endDate = null,
        public int $roundCount = 0,
        public bool $hasRegistrationLink = false,
        public bool $registrationManaged = false,
        public null|int $capacity = null,
        public null|DateTimeImmutable $registrationOpensAt = null,
        public null|DateTimeImmutable $registrationClosesAt = null,
        public null|string $registrationTimezone = null,
        public bool $hasResults = false,
        public bool $isPublic = true,
        // one of several sessions (rounds on separate days, OccurrenceDates::sessions()); null for the common case
        public null|OccurrenceSession $session = null,
        // the day of the last round dating it (OccurrenceDates::$lastRoundDay); null without rounds
        public null|DateTimeImmutable $lastRoundDay = null,
        // the first round of the occurrence or session (OccurrenceDates::$firstRound) - its start time; null without rounds
        public null|OccurrenceRound $firstRound = null,
        // the external registration link, only while registration is not managed here
        public null|string $registrationLink = null,
        // its organization: a one-time event's own, an edition's series' (docs/features/organizations/README.md)
        public null|OrganizationRef $organization = null,
        // "Who can enter": its own, else its series'
        public null|string $eligibility = null,
        // what kind of event: its own, else its series' - null = not set
        public null|EventTypes $eventTypes = null,
        // a draft itself, or an edition of a draft series - only its team ever gets such a row
        public bool $isDraft = false,
        // the zone its days are in (OccurrenceDates::$zone) - its "today" is today there
        public null|string $zone = null,
        // its own rounds (of a session of several: the session's), in start order - their categories and revealed
        // puzzle names (docs/features/events-page/high-frequency-series.md "Events pages")
        public array $rounds = [],
        // the logo it shows (EventLogo: its own `logo`, else its series', else its publicly visible organization's) and
        // where that comes from - a series page's rows show only an edition's own, an organization page's leave out its own
        public null|EventLogo $effectiveLogo = null,
    ) {
    }

    /**
     * The categories of its rounds (RoundCategory values), each once, in the enum's order: solo, duo, team
     *
     * @return list<string>
     */
    public function roundCategories(): array
    {
        $present = array_map(static fn (OccurrenceRound $round): null|string => $round->category, $this->rounds);

        return array_values(array_filter(
            array_map(static fn (RoundCategory $category): string => $category->value, RoundCategory::cases()),
            static fn (string $category): bool => in_array($category, $present, true),
        ));
    }

    /**
     * The names of its rounds' revealed puzzles, each once, in round order - never a puzzle a round keeps secret
     * (OccurrenceRounds::SQL_JOIN_WITH_RESULTS leaves those out)
     *
     * @return list<string>
     */
    public function puzzleNames(): array
    {
        $names = [];

        foreach ($this->rounds as $round) {
            foreach ($round->puzzleNames as $name) {
                if (in_array($name, $names, true) === false) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * How many results its rounds' pages list for this viewer (ShownRoundResults) - 0 also when it only has a link to its
     * results ($hasResults)
     */
    public function resultsCount(): int
    {
        return array_sum(array_map(static fn (OccurrenceRound $round): int => $round->resultsCount, $this->rounds));
    }

    public function isEdition(): bool
    {
        return $this->seriesId !== null;
    }

    /**
     * @param DateTimeImmutable $now the instant - its day is read in the occurrence's own zone
     */
    public function status(DateTimeImmutable $now): EventOccurrenceStatus
    {
        return $this->dates()->status($now, $this->isEdition(), $this->isOnline);
    }

    /**
     * Today in the occurrence's own zone - what its "Tomorrow", "This weekend", "In 3 days" label counts from, the
     * same day status() reads (its date is a day there)
     */
    public function today(DateTimeImmutable $now): DateTimeImmutable
    {
        return OccurrenceDates::localDay($now, $this->dates()->zone());
    }

    public function dates(): OccurrenceDates
    {
        return new OccurrenceDates($this->startDate, $this->endDate, $this->lastRoundDay, $this->session, $this->firstRound, $this->zone);
    }

    public function isLongRunning(): bool
    {
        if ($this->startDate === null || $this->endDate === null) {
            return false;
        }

        return (int) $this->startDate->diff($this->endDate)->days > EventsPageBuilder::LONG_RUN_DAYS;
    }

    /**
     * The edition's own name, without the series name it may start with ("#168" of "Euro Jigsaw Jam #168" - the lines
     * put the series in front) - null for a one-time event and when it equals the series name (EditionName).
     */
    public function editionName(): null|string
    {
        if ($this->seriesName === null) {
            return null;
        }

        return EditionName::withoutSeries($this->name, $this->seriesName);
    }

    /**
     * The session's label (its one round's name) - null when it only repeats the name or the edition's name
     */
    public function sessionLabel(): null|string
    {
        $label = trim((string) $this->session?->label);

        if ($label === '') {
            return null;
        }

        foreach ([$this->isEdition() ? $this->seriesName : $this->name, $this->editionName()] as $name) {
            if ($name !== null && mb_strtolower(trim($name)) === mb_strtolower($label)) {
                return null;
            }
        }

        return $label;
    }

    /**
     * The line under the name: the edition's own name and the session's label, as far as there are any -
     * "Season One · Sprint 3".
     */
    public function subtitle(): null|string
    {
        $parts = array_values(array_filter([$this->editionName(), $this->sessionLabel()], static fn (null|string $part): bool => $part !== null));

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * Only for an event whose registration MySpeedPuzzling manages. Without a closing time the window closes when the
     * occurrence is over (its last day in the registration zone).
     */
    public function registrationAvailability(DateTimeImmutable $now): null|RegistrationAvailability
    {
        if ($this->registrationManaged === false) {
            return null;
        }

        if ($this->isPublic === false) {
            return RegistrationAvailability::NotPublic;
        }

        $zone = RoundTimezone::resolve($this->registrationTimezone, $this->countryCode?->name);

        return RegistrationAvailability::ofWindow(
            $now,
            $this->registrationOpensAt,
            $this->registrationClosesAt,
            RegistrationAvailability::eventEndsAt($this->startDate, $this->endDate, $zone),
        );
    }

    public function registrationZone(): string
    {
        return RoundTimezone::resolve($this->registrationTimezone, $this->countryCode?->name);
    }

    public function reference(): CompetitionReference
    {
        return new CompetitionReference(
            name: $this->name,
            slug: $this->slug,
            seriesName: $this->seriesName,
            seriesSlug: $this->seriesSlug,
        );
    }
}
