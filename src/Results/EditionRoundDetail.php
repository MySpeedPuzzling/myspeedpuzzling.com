<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Results\League\LeagueLink;
use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Services\ResultDateFormatter;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\EventTime;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundDay;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use SpeedPuzzling\Web\Value\RoundTimezone;

readonly final class EditionRoundDetail
{
    /**
     * @param array<EditionRoundPuzzle> $puzzles
     * @param list<RoundPuzzleSlot> $puzzleSlots a `pick` round's puzzles as places with their labels (RoundPuzzlesVisibleNow,
     *                                          hidden ones by their label only) - empty for every other round
     * @param list<LeagueLink> $leagues
     */
    public function __construct(
        public string $id,
        public string $name,
        public DateTimeImmutable $startsAt,
        // null = no limit given (CompetitionRound::$minutesLimit)
        public null|int $minutesLimit,
        public RoundCategory $category,
        public null|string $badgeBackgroundColor,
        public null|string $badgeTextColor,
        public array $puzzles,
        // What the round is shown in - see RoundBadgeColor (organiser's colour or palette, contrast-safe text)
        public string $color,
        public string $textColor,
        public null|string $slug = null,
        public null|string $resultsLink = null,
        // The zone startsAt is shown in - see RoundTimezone
        public string $timezone = RoundTimezone::FALLBACK,
        // Nobody said where the event is - $timezone is only the fallback, named without a place (timezone_name())
        public bool $timezoneAssumed = false,
        // The organiser published the round's official results (docs/features/competitions-management/official-results.md)
        public bool $resultsPublished = false,
        // The round's online timing has live video on - the studio has a watch page (docs/features/online-competitions/)
        public bool $onlineVideo = false,
        // false = only the day is known, $startsAt is noon of it - pages show no time (CompetitionRound::$startTimeKnown)
        public bool $startTimeKnown = true,
        // How the round's puzzles are solved, and K of a `pick` round (competition toolkit A2)
        public RoundPuzzleFormat $puzzleFormat = RoundPuzzleFormat::Total,
        public null|int $puzzlesToSolve = null,
        public array $puzzleSlots = [],
        // The round's stopwatch start while it has one (GetEditionRounds) - startedAt() lets an early start win
        public null|DateTimeImmutable $stopwatchStartedAt = null,
        // A published round that is a night of public leagues (published, public home): the round results page links
        // their tables - what a result counts as there is the league's to say (round-results.md "Divisions")
        public array $leagues = [],
        // false = played on one of the 7 days from $startsAt, which one is not known yet - pages show its week, never
        // that day (RoundDay, CompetitionRound::$dayKnown)
        public bool $dayKnown = true,
        // A published round with accepted unofficial results (docs/features/online-competitions/venue-parts.md §5) - its
        // results page shows them apart, under the official ones
        public bool $hasUnofficialResults = false,
        // The event's "Allow spectators" (online_stage_settings, venue-parts.md §3 "As built: S") - with $onlineVideo the
        // round's "Watch live" leads to "Watch the stage"; off = no public page, so no link
        public bool $spectatorsAllowed = false,
        // The event's Broadcast on, this round with online timing: the organiser's stored YouTube link ("Watch the
        // broadcast", venue-parts.md §3 "As built: B") - null otherwise
        public null|string $broadcastYoutubeUrl = null,
        // What the name says when we made it ourselves (RoundNames)
        public null|GeneratedRoundName $generatedName = null,
    ) {
    }

    /**
     * The start in the round's own zone: what its pages write as the day
     */
    public function localStartsAt(): DateTimeImmutable
    {
        return $this->startsAt->setTimezone(new DateTimeZone($this->timezone));
    }

    /**
     * Whether the event lasts one day and the round is on it: then the event's own dates, at the top of its page, say the
     * round's day too. No last day is one day, as the pages write it (EventDateFormatter).
     */
    public function isOnTheOnlyDayOf(null|DateTimeImmutable $dateFrom, null|DateTimeImmutable $dateTo): bool
    {
        $day = $dateFrom?->format('Y-m-d');

        return $this->dayKnown
            && $day !== null
            && ($dateTo === null || $dateTo->format('Y-m-d') === $day)
            && $this->localStartsAt()->format('Y-m-d') === $day;
    }

    /**
     * Whether a time added to the round says its day where the page says the round's day above the list
     * (round_results/_player_times.html.twig): only when it is another day. The day before and the day after are the
     * same day somewhere else in the world. What is known only to a month or a year, and any time of a round whose day
     * is not known, is always said.
     */
    public function saysDayOf(RoundResult $result): bool
    {
        if ($result->finishedAt === null) {
            return false;
        }

        if (!$this->dayKnown || $result->datePrecision !== DatePrecision::Day) {
            return true;
        }

        // Both as calendar days without a zone: the round's in its own zone, the result's as its row writes it
        $roundDay = new DateTimeImmutable($this->localStartsAt()->format('Y-m-d'));
        $resultDay = new DateTimeImmutable(ResultDateFormatter::machine($result->finishedAt, $result->datePrecision));

        return $roundDay->diff($resultDay)->days > 1;
    }

    /**
     * Its time with the zone named, as the detail pages say it - null while only the day (or the week) is known
     */
    public function startTime(): null|EventTime
    {
        return $this->startTimeKnown ? EventTime::fromRound($this) : null;
    }

    /**
     * The start clock-driven things read (RoundDay)
     */
    public function latestStartsAt(): DateTimeImmutable
    {
        return RoundDay::latestStart($this->startsAt, $this->dayKnown);
    }

    /**
     * When the round began for the pages that ask "has it started / is it over": its schedule - or its stopwatch's start
     * when the organisers started it before the schedule (a rehearsal, a demo built on the real dates months ahead -
     * spws-demo-ux-leftovers.md §4). A stopwatch started late changes nothing: the schedule already said "started".
     */
    public function startedAt(DateTimeImmutable $now): DateTimeImmutable
    {
        // A day not known yet: the schedule says "started" on the last day of its week (RoundDay)
        $scheduled = $this->latestStartsAt();

        if ($this->stopwatchStartedAt !== null && $this->stopwatchStartedAt <= $now && $this->stopwatchStartedAt < $scheduled) {
            return $this->stopwatchStartedAt;
        }

        return $scheduled;
    }

    /**
     * The round is over: its time ran out counted from startedAt() - or its results are published while it has not
     * begun yet (done, its schedule still ahead: started early and published, a demo built on the real dates months
     * ahead - spws-demo-ux-leftovers.md §9). A round published while its time still runs stays live, as before.
     */
    public function isOverAt(DateTimeImmutable $now): bool
    {
        $startedAt = $this->startedAt($now);

        return $startedAt->modify('+' . ($this->minutesLimit ?? 0) . ' minutes') <= $now
            || ($this->resultsPublished && $startedAt > $now);
    }

    public function isPick(): bool
    {
        return $this->puzzleFormat === RoundPuzzleFormat::Pick && $this->puzzlesToSolve !== null;
    }

    /**
     * The puzzles of a `pick` round of K ≥ 2 that get their own ranking on the public round page - "challenges" of a
     * solve-all block (real events W4, world-series-rules.md "Review amendments"): only puzzles shown to everybody (a
     * hidden puzzle's ranking would tell how it went before its reveal). Empty for every other round.
     *
     * @return list<RoundPuzzleSlot>
     */
    public function challengeSlots(): array
    {
        if ($this->isPick() === false || $this->puzzlesToSolve < 2) {
            return [];
        }

        return array_values(array_filter($this->puzzleSlots, static fn (RoundPuzzleSlot $slot): bool => $slot->isHidden() === false));
    }

    /**
     * The challenge `?challenge=` names - its place in the round (1..N) or its label (any case) - or null when it names
     * none of challengeSlots().
     */
    public function challengeSlot(null|string $challenge): null|RoundPuzzleSlot
    {
        $challenge = trim((string) $challenge);

        if ($challenge === '') {
            return null;
        }

        $slots = $this->challengeSlots();

        foreach ($slots as $slot) {
            if ((string) $slot->position === $challenge) {
                return $slot;
            }
        }

        foreach ($slots as $slot) {
            if (mb_strtolower($slot->label) === mb_strtolower($challenge)) {
                return $slot;
            }
        }

        return null;
    }
}
