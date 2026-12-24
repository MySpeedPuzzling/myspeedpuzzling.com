<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\EventDetail;

use SpeedPuzzling\Web\Results\EditionRoundDetail;
use SpeedPuzzling\Web\Results\EventsPage\DateLeaf;
use SpeedPuzzling\Web\Results\EventsPage\WhenLabel;
use SpeedPuzzling\Web\Value\EventTime;
use SpeedPuzzling\Web\Value\RoundStatus;

/**
 * One round of the timeline: `<li id="round-<id>">` - the anchor the events page and the series page link sessions to.
 */
readonly final class TimelineRound
{
    public function __construct(
        public EditionRoundDetail $round,
        // the round's day in its own zone; muted once over
        public DateLeaf $leaf,
        public RoundStatus $status,
        // Live and Next only: "Live", "Today", "Tomorrow", "This weekend", "In 13 days"
        public null|WhenLabel $when,
        // null = only the round's day is known (EditionRoundDetail::$startTimeKnown)
        public null|EventTime $time,
        // behind "Show N earlier rounds"
        public bool $folded,
        // the round results page - public pages (and a draft's page for its team, its preview), rounds with a slug and something to show
        public null|string $resultsUrl,
        // the organiser published the official results
        public bool $officialResults,
        // signed in, the page is public, the round started
        public null|string $addTimeUrl,
        // at least one puzzle is shown (secret ones are dropped by the read model)
        public bool $puzzlesAnnounced,
        // the studio's watch page - a public page, live video available and on, until a while after the round
        public null|string $watchUrl = null,
        // The round's analytics studio (docs/features/competitions-management/analytics-studio.md §8) - a public page and a
        // round with a slug, before its results too: commentators prepare before the round
        public null|string $analyticsStudioUrl = null,
        // "Watch the broadcast" of the round's day - a public page, the event's Broadcast on with a YouTube stream, until a
        // while after the round (venue-parts.md §3 "As built: B"); next to "Watch live" when both exist
        public null|string $broadcastWatchUrl = null,
    ) {
    }

    public function isPast(): bool
    {
        return $this->status === RoundStatus::Past;
    }
}
