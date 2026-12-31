<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Organizations;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\EventsPage\DateLeaf;
use SpeedPuzzling\Web\Results\EventsPage\ManageRef;
use SpeedPuzzling\Web\Results\EventsPage\Place;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageBuilder;
use SpeedPuzzling\Web\Value\EventOccurrenceStatus;
use SpeedPuzzling\Web\Value\EventType;
use SpeedPuzzling\Web\Value\FollowTarget;

/**
 * One one-time event of the organization page's "What we run" that is not over yet (docs/features/organizations/
 * README.md): name, place or Online, its dates, "Who can enter", a follow star. Sessions of one event are one card.
 */
readonly final class OrganizationEventCard
{
    public function __construct(
        public string $competitionId,
        public string $name,
        public null|string $url,
        public Place $place,
        public bool $isOnline,
        // the first day still to come (its first session not over yet); null without a date
        public null|DateTimeImmutable $from,
        // its last day, when it is not $from
        public null|DateTimeImmutable $to,
        // Live, Upcoming, Ongoing or Tba - of its first session not over yet
        public EventOccurrenceStatus $status,
        public null|string $eligibility,
        // null unless the event is publicly visible
        public null|FollowTarget $followTarget,
        public bool $following,
        public ManageRef $manage,
        public bool $isDraft,
        // waiting for approval - and not a draft
        public bool $isPending,
        // the kinds of event shown (EventTypes::shownOf())
        /** @var list<EventType> */
        public array $eventTypes = [],
        // It starts in another year than now - the date tile does not say which
        public bool $saysYear = false,
        // One long run from $from to $to, as its row in "Coming up" says it - not sessions weeks apart
        public bool $isLongRun = false,
    ) {
    }

    /**
     * The date tile the card starts with, like the events' rows: a long span shows its first day only, the card says
     * the last one in words
     */
    public function leaf(): DateLeaf
    {
        return new DateLeaf($this->from, $this->isLongSpan() || $this->status === EventOccurrenceStatus::Ongoing ? null : $this->to);
    }

    /**
     * One long run ($isLongRun) - or sessions weeks apart, which are one card
     */
    public function isLongSpan(): bool
    {
        return $this->from !== null && $this->to !== null && (int) $this->from->diff($this->to)->days > EventsPageBuilder::LONG_RUN_DAYS;
    }

    public function isLive(): bool
    {
        return $this->status === EventOccurrenceStatus::Live;
    }
}
