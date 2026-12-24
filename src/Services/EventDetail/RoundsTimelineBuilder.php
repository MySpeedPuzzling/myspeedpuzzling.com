<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventDetail;

use DateTimeImmutable;
use SpeedPuzzling\Web\Controller\CompetitorPage\CompetitorListController;
use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Results\EditionRoundDetail;
use SpeedPuzzling\Web\Results\PublishedStandingRef;
use SpeedPuzzling\Web\Results\EventDetail\RoundsTimeline;
use SpeedPuzzling\Web\Results\EventDetail\TimelineStanding;
use SpeedPuzzling\Web\Results\EventDetail\TimelineRound;
use SpeedPuzzling\Web\Results\EventsPage\DateLeaf;
use SpeedPuzzling\Web\Results\EventsPage\WhenLabel;
use SpeedPuzzling\Web\Services\EventsPage\EventRowFactory;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Value\RoundDay;
use SpeedPuzzling\Web\Value\EventOccurrenceStatus;
use SpeedPuzzling\Web\Value\EventTime;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\OccurrenceDates;
use SpeedPuzzling\Web\Value\OccurrenceRound;
use SpeedPuzzling\Web\Value\RoundStatus;
use SpeedPuzzling\Web\Value\YoutubeVideoId;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The rounds timeline of the edition and one-time event pages (docs/features/events-page/detail-pages.md "Rounds
 * timeline", detail-pages-plan.md 1.3): one row per round (schedule order; rounds on separate dates show "Coming up"
 * then "Past" newest first - RoundsTimeline::byDates()), past / live / next / later, earlier rounds folded, the links each round offers (results, its analytics studio, add a time, watch its studio live) - and the page's dates, from the same
 * sessions rule as the events page (OccurrenceDates::sessions()). Pure apart from the URL generator and whether a media
 * server is configured; each rule has a test in RoundsTimelineBuilderTest.
 */
readonly final class RoundsTimelineBuilder
{
    // The studio may go on after a round (the host talks to the finishers): its "Watch live" stays this long after the
    // round's time limit (docs/features/online-competitions/contracts/phase-1b.md §5 `online_watch`)
    public const int WATCH_AFTER_END_HOURS = 3;

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private LiveVideoSettings $liveVideoSettings,
    ) {
    }

    /**
     * @param list<EditionRoundDetail> $rounds GetEditionRounds::forCompetition() - by start, ties by id
     * @param array<string, int> $resultsPerRound round id => results (CountCompetitionResults::perRound())
     * @param list<PublishedStandingRef> $standings the event's published standings (CompetitionEvent::$publishedStandings)
     */
    public function build(
        CompetitionReference $event,
        string $competitionId,
        array $rounds,
        bool $isOnline,
        bool $isPublic,
        array $resultsPerRound,
        bool $canAddTime,
        null|DateTimeImmutable $dateFrom,
        null|DateTimeImmutable $dateTo,
        DateTimeImmutable $now,
        // the zone of an event without rounds - RoundTimezone::resolve(null, its country, its series' country)
        string $zone = 'UTC',
        array $standings = [],
        // The event declared advancement steps (CompetitionEvent::hasBracket(), competition toolkit A9)
        bool $hasBracket = false,
        // The event has competitor pages on (CompetitionEvent::$competitorPages) - its competitor list exists
        bool $competitorPages = false,
        // The caller checked that the event is hidden as a draft and the viewer may edit it: its round results pages are
        // the team's preview (docs/features/organizations/README.md "Drafts"), so its rounds link them like a public
        // page's - nothing else of a public page (standings, bracket, studio, video) comes with it
        bool $draftPreview = false,
    ): RoundsTimeline {
        // A round started early by its stopwatch counts from that start, a published one is over (EditionRoundDetail::isOverAt())
        $isPastAt = static fn (EditionRoundDetail $round): bool => $round->isOverAt($now);

        // Next: the first round not over - a running one counts, a published one never
        $nextRoundId = null;

        foreach ($rounds as $round) {
            if ($isPastAt($round) === false) {
                $nextRoundId = $round->id;

                break;
            }
        }

        // ... a round running now wins over an earlier-scheduled one still ahead (started early by its stopwatch -
        // spws-demo-ux-leftovers.md §4); with no early start this is the round found above
        foreach ($rounds as $round) {
            if ($isPastAt($round) === false && $round->startedAt($now) <= $now) {
                $nextRoundId = $round->id;

                break;
            }
        }

        // Folded: the past rounds before the latest past one, only when a next round exists
        $pastIds = array_values(array_map(
            static fn (EditionRoundDetail $round): string => $round->id,
            array_filter($rounds, $isPastAt),
        ));
        $foldedIds = $nextRoundId !== null ? array_slice($pastIds, 0, max(0, count($pastIds) - 1)) : [];

        $timelineRounds = [];
        $roundsWithResults = 0;
        // Live video needs a media server - without one (production until ADR D78) no round has a watch page
        $videoAvailable = $isPublic && $this->liveVideoSettings->isAvailable();

        foreach ($rounds as $round) {
            $started = $round->startedAt($now) <= $now;
            $past = $isPastAt($round);
            $status = match (true) {
                $past => RoundStatus::Past,
                $started => RoundStatus::Live,
                $round->id === $nextRoundId => RoundStatus::Next,
                default => RoundStatus::Later,
            };

            $hasResults = ($resultsPerRound[$round->id] ?? 0) > 0 || $round->resultsPublished;

            if ($hasResults) {
                $roundsWithResults++;
            }

            $localDay = OccurrenceDates::localDay($round->startsAt, $round->timezone);

            $timelineRounds[] = new TimelineRound(
                round: $round,
                // A day not known yet: its week, never a made-up day (RoundDay)
                leaf: new DateLeaf(
                    from: $localDay,
                    to: $round->dayKnown ? null : $localDay->modify(sprintf('+%d days', RoundDay::DAYS_OF_WEEK - 1)),
                ),
                status: $status,
                when: self::when($status, $round, $now),
                time: $round->startTimeKnown ? EventTime::fromRound($round) : null,
                folded: in_array($round->id, $foldedIds, true),
                resultsUrl: ($isPublic || $draftPreview) && $hasResults ? $this->resultsUrl($event, $round) : null,
                officialResults: $round->resultsPublished,
                addTimeUrl: $canAddTime && $started ? $this->addTimeUrl($competitionId, $round) : null,
                puzzlesAnnounced: $round->puzzles !== [],
                // Only while the event allows spectators: the address moves to the day's "Watch the stage" (venue-parts.md
                // §3 "As built: S"), off = no public page
                watchUrl: $videoAvailable && $round->onlineVideo && $round->spectatorsAllowed && self::stillWatchable($round, $now)
                    ? $this->urlGenerator->generate('online_watch', ['roundId' => $round->id])
                    : null,
                analyticsStudioUrl: $isPublic ? $this->analyticsStudioUrl($event, $round) : null,
                broadcastWatchUrl: $isPublic && YoutubeVideoId::fromLink($round->broadcastYoutubeUrl) !== null && self::stillWatchable($round, $now)
                    ? $this->urlGenerator->generate('online_broadcast_watch', [
                        'competitionId' => strtolower($competitionId),
                        'day' => LiveVideoScope::hallOn($competitionId, $round->startsAt, $round->timezone),
                    ])
                    : null,
            );
        }

        $sessions = OccurrenceDates::sessions($dateFrom, $dateTo, array_map(
            static fn (EditionRoundDetail $round): OccurrenceRound => new OccurrenceRound(
                id: $round->id,
                name: $round->name,
                startsAt: $round->startsAt,
                zone: $round->timezone,
                zoneAssumed: $round->timezoneAssumed,
                startTimeKnown: $round->startTimeKnown,
            ),
            $rounds,
        ), $zone);

        $first = $sessions[0];
        $last = $sessions[count($sessions) - 1];
        $isLive = array_any($timelineRounds, static fn (TimelineRound $round): bool => $round->status === RoundStatus::Live);

        // Without rounds the span decides (a one-day event is live on its day)
        if ($rounds === []) {
            $isLive = $first->status($now, $event->seriesName !== null, $isOnline) === EventOccurrenceStatus::Live;
        }

        $firstRound = $rounds[0] ?? null;
        // Today in the event's zone, like its status
        $today = OccurrenceDates::localDay($now, $first->zone());
        $runsUntilEnd = $rounds === []
            && $first->start !== null
            && $first->end !== null
            && (int) $first->start->diff($first->end)->days > 31
            && $first->start <= $today
            && $first->end >= $today;
        $zones = array_unique(array_map(static fn (EditionRoundDetail $round): string => $round->timezone, $rounds));

        return new RoundsTimeline(
            rounds: $timelineRounds,
            nextRoundId: $nextRoundId,
            foldedCount: count($foldedIds),
            sessions: $sessions,
            start: $first->start,
            end: $last->end ?? $last->start,
            isLive: $isLive,
            roundsWithResults: $roundsWithResults,
            zone: $firstRound?->timezone,
            zoneAssumed: $firstRound !== null && $firstRound->timezoneAssumed,
            runsUntilEnd: $runsUntilEnd,
            mixedZones: count($zones) > 1,
            // Standings pages of an event that is not public answer 404 - no links to them
            standings: $isPublic ? $this->standings($event, $standings) : [],
            // The bracket page of an event that is not public answers 404 too
            bracketUrl: $isPublic && $hasBracket ? $this->bracketUrl($event) : null,
            // The list answers whoever may see this page (a draft's page is its team's, and so is its list)
            competitorsUrl: $competitorPages ? $this->urlGenerator->generate(CompetitorListController::ROUTE, ['competitionId' => strtolower($competitionId)]) : null,
        );
    }

    /**
     * Before the round, while it runs and WATCH_AFTER_END_HOURS after its time limit - not on an old round's row
     */
    private static function stillWatchable(EditionRoundDetail $round, DateTimeImmutable $now): bool
    {
        return $round->startsAt->modify(sprintf('+%d minutes +%d hours', $round->minutesLimit ?? 0, self::WATCH_AFTER_END_HOURS)) > $now;
    }

    /**
     * Live: "Live"; Next: "Today" on the round's own day, else the events page's words by local days ("Tomorrow",
     * "This weekend", "In 13 days", nothing beyond 30 days)
     */
    private static function when(RoundStatus $status, EditionRoundDetail $round, DateTimeImmutable $now): null|WhenLabel
    {
        if ($status === RoundStatus::Live) {
            return new WhenLabel(WhenLabel::LIVE, 0, false);
        }

        // "Today", "In 3 days" would name a day nobody knows yet (RoundDay)
        if ($status !== RoundStatus::Next || $round->dayKnown === false) {
            return null;
        }

        $roundDay = OccurrenceDates::localDay($round->startsAt, $round->timezone);
        $today = OccurrenceDates::localDay($now, $round->timezone);

        if ($roundDay == $today) {
            return new WhenLabel(WhenLabel::TODAY, 0, true);
        }

        return EventRowFactory::when(EventOccurrenceStatus::Upcoming, $roundDay, $today);
    }

    /**
     * @param list<PublishedStandingRef> $standings
     * @return list<TimelineStanding>
     */
    private function standings(CompetitionReference $event, array $standings): array
    {
        $links = [];

        foreach ($standings as $standing) {
            $url = match ($event->routeName()) {
                'event_detail' => $this->urlGenerator->generate('event_standing', [
                    'slug' => (string) $event->slug,
                    'standingSlug' => $standing->slug,
                ]),
                'edition_detail' => $this->urlGenerator->generate('edition_standing', [
                    'seriesSlug' => (string) $event->seriesSlug,
                    'editionSlug' => (string) $event->slug,
                    'standingSlug' => $standing->slug,
                ]),
                default => null,
            };

            if ($url !== null) {
                $links[] = new TimelineStanding($standing->name, $standing->category, $url);
            }
        }

        return $links;
    }

    private function bracketUrl(CompetitionReference $event): null|string
    {
        return match ($event->routeName()) {
            'event_detail' => $this->urlGenerator->generate('event_bracket', ['slug' => (string) $event->slug]),
            'edition_detail' => $this->urlGenerator->generate('edition_bracket', [
                'seriesSlug' => (string) $event->seriesSlug,
                'editionSlug' => (string) $event->slug,
            ]),
            default => null,
        };
    }

    private function resultsUrl(CompetitionReference $event, EditionRoundDetail $round): null|string
    {
        if ($round->slug === null) {
            return null;
        }

        return match ($event->routeName()) {
            'event_detail' => $this->urlGenerator->generate('event_round_results', [
                'slug' => (string) $event->slug,
                'roundSlug' => $round->slug,
            ]),
            'edition_detail' => $this->urlGenerator->generate('edition_round_results', [
                'seriesSlug' => (string) $event->seriesSlug,
                'editionSlug' => (string) $event->slug,
                'roundSlug' => $round->slug,
            ]),
            default => null,
        };
    }

    /**
     * The studio page of a slugged round (analytics-studio.md §8, R18) - independent of results; the studio itself
     * answers 404 for a round without a slug or an event that is not public
     */
    private function analyticsStudioUrl(CompetitionReference $event, EditionRoundDetail $round): null|string
    {
        if ($round->slug === null) {
            return null;
        }

        return match ($event->routeName()) {
            'event_detail' => $this->urlGenerator->generate('event_analytics_studio', [
                'slug' => (string) $event->slug,
                'roundSlug' => $round->slug,
            ]),
            'edition_detail' => $this->urlGenerator->generate('edition_analytics_studio', [
                'seriesSlug' => (string) $event->seriesSlug,
                'editionSlug' => (string) $event->slug,
                'roundSlug' => $round->slug,
            ]),
            default => null,
        };
    }

    /**
     * The add-time form with the event chosen - and the puzzle, when the round has exactly one with its picture shown
     */
    private function addTimeUrl(string $competitionId, EditionRoundDetail $round): string
    {
        $parameters = ['competition' => $competitionId];

        if (count($round->puzzles) === 1) {
            $puzzle = array_values($round->puzzles)[0];

            if ($puzzle->imageHidden === false) {
                $parameters['puzzleId'] = $puzzle->puzzleId;
            }
        }

        return $this->urlGenerator->generate('puzzle_add', $parameters);
    }
}
