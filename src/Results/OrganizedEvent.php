<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\EventOccurrenceStatus;
use SpeedPuzzling\Web\Value\OccurrenceDates;
use SpeedPuzzling\Web\Value\OrganizerBadge;
use SpeedPuzzling\Web\Value\UnpublishBlocker;

/**
 * One item of "Manage events" (docs/features/events-page/README.md): a one-time event, an edition the viewer organises
 * directly, a series or an organization (docs/features/organizations/README.md) - drafts, waiting for approval and
 * rejected ones included.
 */
readonly final class OrganizedEvent
{
    public const string KIND_EVENT = 'event';
    public const string KIND_EDITION = 'edition';
    public const string KIND_SERIES = 'series';
    public const string KIND_ORGANIZATION = 'organization';

    /**
     * @param 'event'|'edition'|'series'|'organization' $kind
     * @param list<UnpublishBlocker> $unpublishBlockers
     */
    public function __construct(
        public string $kind,
        public string $id,
        public string $name,
        public null|string $seriesId = null,
        public null|string $seriesName = null,
        public null|string $slug = null,
        public null|string $seriesSlug = null,
        public bool $isOnline = false,
        public null|string $location = null,
        public null|CountryCode $countryCode = null,
        public null|DateTimeImmutable $startDate = null,
        public null|DateTimeImmutable $endDate = null,
        public int $roundCount = 0,
        // the day of the last round dating it (OccurrenceDates::$lastRoundDay)
        public null|DateTimeImmutable $lastRoundDay = null,
        // the zone its days are in (OccurrenceDates::$zone)
        public null|string $zone = null,
        public bool $isApproved = false,
        public null|string $rejectionReason = null,
        public bool $isRejected = false,
        public int $editionCount = 0,
        // Series: the start of the earliest edition that is not over (live or upcoming)
        public null|DateTimeImmutable $nextEditionDate = null,
        // Series: the zone that edition's days are in
        public null|string $nextEditionZone = null,
        // Series: the start of the latest edition that is over
        public null|DateTimeImmutable $lastEditionDate = null,
        // A draft itself - for an edition also when its series is one
        public bool $isDraft = false,
        // The organization it is under (a one-time event's own, a series' or an edition's series'), null for an
        // organization itself
        public null|string $organizationId = null,
        // Organization: its series and one-time events
        public int $seriesCount = 0,
        public int $eventCount = 0,
        // Its own draft flag (Publish acts on it) - an edition of a draft series may be published itself already
        public bool $ownDraft = false,
        // An edition whose series is a draft - it is published through its series
        public bool $seriesIsDraft = false,
        // What keeps it from going back to draft (UnpublishBlockers) - "Manage events" offers Unpublish only without any
        public array $unpublishBlockers = [],
        // Organization: its results sources (docs/features/event-results-import/results-import-page.md) - "Results
        // import" in its menu only when it has one
        public int $resultsSourceCount = 0,
        // An event or an edition: the name of the organization it is under, and whether everybody may know it
        // (IsOrganizationPubliclyVisible) - a draft's name is its team's
        public null|string $organizationName = null,
        public bool $organizationIsPublic = false,
        // An event or an edition: its own days as its organiser set them ($startDate is the next session's)
        public null|DateTimeImmutable $dateFrom = null,
        public null|DateTimeImmutable $dateTo = null,
        // Series or organization: the leagues it is the home of - it can't be deleted before them
        public int $leagueCount = 0,
        // An event or an edition played on separate days: one of them is over already ($startDate is the next one's)
        public bool $hasBegun = false,
        // An event or an edition: its organisation has an online venue ("Check-ins" in its menu)
        public bool $hasOnlineVenue = false,
        // Series: one of its editions is played on several dates itself (a place with its weeks) - "4 events", not "4 dates"
        public bool $editionsHoldSeveralDates = false,
    ) {
    }

    public function isEdition(): bool
    {
        return $this->kind === self::KIND_EDITION;
    }

    /**
     * Not empty: an organization with series, one-time events or leagues can't be deleted (OrganizationNotEmpty)
     */
    public function isEmptyOrganization(): bool
    {
        return $this->isOrganization() && $this->seriesCount === 0 && $this->eventCount === 0 && $this->leagueCount === 0;
    }

    /**
     * Waiting for an admin's approval - a draft is not submitted yet, so an admin has nothing to decide
     */
    public function awaitsApproval(): bool
    {
        return $this->isApproved === false && $this->isRejected === false && $this->isDraft === false;
    }

    public function isSeries(): bool
    {
        return $this->kind === self::KIND_SERIES;
    }

    public function isOrganization(): bool
    {
        return $this->kind === self::KIND_ORGANIZATION;
    }

    /**
     * @param DateTimeImmutable $now the instant - a day is read in the event's (the next edition's) own zone
     */
    public function badge(DateTimeImmutable $now): OrganizerBadge
    {
        if ($this->isRejected) {
            return OrganizerBadge::Rejected;
        }

        // A draft that also waits for approval shows Draft - it is submitted by publishing it
        if ($this->isDraft) {
            return OrganizerBadge::Draft;
        }

        if ($this->isApproved === false) {
            return OrganizerBadge::WaitingForApproval;
        }

        // An approved, published organization has no dates of its own
        if ($this->isOrganization()) {
            return OrganizerBadge::DateNotSet;
        }

        if ($this->isSeries()) {
            if ($this->nextEditionDate !== null) {
                return $this->nextEditionDate <= OccurrenceDates::localDay($now, $this->nextEditionZone ?? 'UTC') ? OrganizerBadge::Live : OrganizerBadge::Upcoming;
            }

            return $this->lastEditionDate !== null ? OrganizerBadge::Past : OrganizerBadge::DateNotSet;
        }

        $status = new OccurrenceDates($this->startDate, $this->endDate, $this->lastRoundDay, zone: $this->zone)->status($now, $this->kind === self::KIND_EDITION, $this->isOnline);

        return match ($status) {
            EventOccurrenceStatus::Live => OrganizerBadge::Live,
            // A long span without rounds that is running - for its organiser it is live
            EventOccurrenceStatus::Ongoing => $this->startDate !== null ? OrganizerBadge::Live : OrganizerBadge::DateNotSet,
            EventOccurrenceStatus::Upcoming => $this->hasBegun ? OrganizerBadge::UnderWay : OrganizerBadge::Upcoming,
            EventOccurrenceStatus::Past => OrganizerBadge::Past,
            default => OrganizerBadge::DateNotSet,
        };
    }

    public function reference(): CompetitionReference
    {
        // An organization's page is organization_detail - the reference only names it (C links it)
        if ($this->isOrganization()) {
            return new CompetitionReference(name: $this->name, slug: null);
        }

        if ($this->isSeries()) {
            return new CompetitionReference(name: $this->name, slug: $this->slug, isSeries: true);
        }

        return new CompetitionReference(
            name: $this->name,
            slug: $this->slug,
            seriesName: $this->seriesName,
            seriesSlug: $this->seriesSlug,
        );
    }
}
