<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\EventDetail;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\OccurrenceDates;
use SpeedPuzzling\Web\Value\RoundStatus;

/**
 * The rounds of an edition or a one-time event as the timeline shows them (RoundsTimelineBuilder,
 * docs/features/events-page/detail-pages.md "Rounds timeline"), and the dates of the page's header and JSON-LD.
 * $rounds stays in schedule order for every reader; the display order of a timeline by dates comes from byDates(),
 * comingUpRounds(), pastShownRounds() and pastFoldedRounds().
 */
readonly final class RoundsTimeline
{
    /**
     * @param list<TimelineRound> $rounds in schedule order
     * @param non-empty-list<OccurrenceDates> $sessions OccurrenceDates::sessions() over every round
     * @param list<TimelineStanding> $standings the published standings (competition toolkit A7) - a public page only
     */
    public function __construct(
        public array $rounds,
        // the first round not over (a running one counts); null when every round is over, or none
        public null|string $nextRoundId,
        // past rounds folded behind "Show N earlier rounds"
        public int $foldedCount,
        public array $sessions,
        // the first session's start, the last session's end ?? start; without rounds date_from/date_to as sessions() gives them
        public null|DateTimeImmutable $start,
        public null|DateTimeImmutable $end,
        // a round (or, without rounds, the event's span) runs now
        public bool $isLive,
        public int $roundsWithResults,
        // of the first round
        public null|string $zone,
        public bool $zoneAssumed,
        // without rounds, a span of more than 31 days that has started and not ended: the header says "Runs until …"
        public bool $runsUntilEnd = false,
        // the rounds name more than one zone - the side column's single zone note would be wrong
        public bool $mixedZones = false,
        public array $standings = [],
        // The public bracket of the declared advancement steps (competition toolkit A9) - a public page only
        public null|string $bracketUrl = null,
        // The event's public competitor list (competition toolkit v2) - only while it has competitor pages on
        public null|string $competitorsUrl = null,
    ) {
    }

    public function hasRounds(): bool
    {
        return $this->rounds !== [];
    }

    /**
     * "Results" stands above the rounds: the published standings, the latest finished round's top 3 (detail-pages.md
     * "Results on the event page")
     */
    public function opensWithResults(null|EventPageResults $results): bool
    {
        return count($this->rounds) > 1 && ($this->standings !== [] || $results?->preview !== null);
    }

    /**
     * The next round (or the one running now) when it is not the first thing of the page's list: "Results", the earlier
     * rounds or the latest past one stand above it. Only then the facts link it - its date stands at the round alone
     */
    public function nextRoundFurtherDown(null|EventPageResults $results): null|TimelineRound
    {
        $first = $this->byDates() ? ($this->comingUpRounds()[0] ?? null) : ($this->rounds[0] ?? null);

        if ($first?->round->id === $this->nextRoundId && $this->opensWithResults($results) === false) {
            return null;
        }

        return $this->nextRound();
    }

    /**
     * The first round not over, a running one before one still ahead; null when every round is over, or none
     */
    public function nextRound(): null|TimelineRound
    {
        return array_find($this->rounds, fn (TimelineRound $round): bool => $round->round->id === $this->nextRoundId);
    }

    /**
     * The past rounds behind "Show N earlier rounds"
     *
     * @return list<TimelineRound>
     */
    public function foldedRounds(): array
    {
        return array_values(array_filter($this->rounds, static fn (TimelineRound $round): bool => $round->folded));
    }

    /**
     * @return list<TimelineRound>
     */
    public function shownRounds(): array
    {
        return array_values(array_filter($this->rounds, static fn (TimelineRound $round): bool => $round->folded === false));
    }

    /**
     * The rounds fall on separate dates (more than one session - a monthly championship): the timeline shows "Coming up"
     * then "Past" newest first (detail-pages.md "Rounds timeline"); one session (a competition day) keeps schedule order
     */
    public function byDates(): bool
    {
        return $this->hasRounds() && count($this->sessions) > 1;
    }

    /**
     * "Coming up" of a timeline by dates: the running rounds first (one started early by its stopwatch may be scheduled
     * after one still ahead), then the next and the later ones in schedule order
     *
     * @return list<TimelineRound>
     */
    public function comingUpRounds(): array
    {
        $live = [];
        $rest = [];

        foreach ($this->rounds as $round) {
            if ($round->status === RoundStatus::Live) {
                $live[] = $round;
            } elseif ($round->status !== RoundStatus::Past) {
                $rest[] = $round;
            }
        }

        return [...$live, ...$rest];
    }

    /**
     * "Past" of a timeline by dates, newest first, without the folded ones (the latest past round while a next one
     * exists; every past round once the event is over)
     *
     * @return list<TimelineRound>
     */
    public function pastShownRounds(): array
    {
        return array_reverse(array_values(array_filter(
            $this->rounds,
            static fn (TimelineRound $round): bool => $round->status === RoundStatus::Past && $round->folded === false,
        )));
    }

    /**
     * The folded past rounds of a timeline by dates, newest first - they follow the latest past round
     *
     * @return list<TimelineRound>
     */
    public function pastFoldedRounds(): array
    {
        return array_reverse($this->foldedRounds());
    }
}
