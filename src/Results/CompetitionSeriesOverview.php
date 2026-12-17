<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\League\LeagueLink;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\EventTypes;

readonly final class CompetitionSeriesOverview
{
    public null|string $link;

    /**
     * @param list<LeagueLink> $leagues
     */
    public function __construct(
        public string $id,
        public string $name,
        public null|string $slug,
        public null|string $logo,
        public null|string $description,
        null|string $link,
        public bool $isOnline,
        public null|string $location,
        public null|CountryCode $locationCountryCode,
        public null|string $addedByPlayerId,
        public null|DateTimeImmutable $approvedAt = null,
        public null|DateTimeImmutable $rejectedAt = null,
        public null|string $addedByPlayerName = null,
        // An organiser-written section shows on the series page - only byId()/bySlug() read it
        public bool $hasPageSections = false,
        // docs/features/organizations/README.md - only byId()/bySlug() read the organization
        public null|OrganizationRef $organization = null,
        public null|string $eligibility = null,
        public null|string $schedule = null,
        public bool $isDraft = false,
        // What kind of events - only byId()/bySlug() read it, null = not set
        public null|EventTypes $eventTypes = null,
        // The public leagues living in this series (leagues PUB) - only byId()/bySlug() read them
        public array $leagues = [],
        // A collection of puzzles people bring is turned on for the whole series
        // (docs/features/collections/event-collections.md) - only byId()/bySlug() read it
        public bool $hasEventCollection = false,
    ) {
        $this->link = $link !== null
            ? $link . (str_contains($link, '?') ? '&' : '?') . 'utm_source=myspeedpuzzling'
            : null;
    }

    /**
     * IsSeriesPubliclyVisible: approved, not rejected, not a draft
     */
    public function isPubliclyVisible(): bool
    {
        return $this->approvedAt !== null && $this->rejectedAt === null && $this->isDraft === false;
    }
}
