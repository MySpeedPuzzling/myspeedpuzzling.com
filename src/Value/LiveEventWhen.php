<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * "Your event is live" - what the pill says about time (docs/features/live-event-shortcut.md "When it starts"): THE rule,
 * with its browser twin in assets/live_event_when.js (the pill counts down in the browser and flips to Live at the
 * second). Both are pinned by one case table, tests/fixtures/live-event-when-cases.json - change all three together.
 *
 * - A round's live window: [start, start + its time limit); without a limit [start, start + 2 h), cut at the event's
 *   next round start when that comes earlier. The start is the stopwatch's while it counts down or runs
 *   (GetLiveEventCandidates), else the scheduled one.
 * - Today's windows: rounds whose start falls on today in their own zone, with a known day and a typed start time -
 *   and a round of an earlier day while its window still runs past midnight (then it alone makes today an event day,
 *   LiveEventShortcuts; the pill goes when it ends).
 * - before: no round of today has started yet - "in 6 h" (from 3 h whole hours, rounded), "in 2 h 30 min" (1-3 h),
 *   "in 25 min" (minutes rounded up), "starting" under a minute.
 * - live: now is inside a window - "Live", the pulsing dot.
 * - between: a round of today started, the next one is ahead - "next in 40 min".
 * - after: today's rounds are over - "Today", a grey dot. unknown: no start time known - "Today" too.
 *
 * Several events (ofMany()): live if one is ("Live · 2 events"), else the soonest start ahead ("2 events · next in
 * 25 min"), else "2 events today".
 */
readonly final class LiveEventWhen
{
    public const string BEFORE = 'before';
    public const string LIVE = 'live';
    public const string BETWEEN = 'between';
    public const string AFTER = 'after';
    public const string UNKNOWN = 'unknown';

    /** The dot's look (`.live-dot.is-…`): pulsing red, still coral, grey */
    public const string DOT_LIVE = 'live';
    public const string DOT_UPCOMING = 'upcoming';
    public const string DOT_TODAY = 'today';

    // A round without a time limit counts as live this long after its start
    public const int LIVE_WITHOUT_LIMIT_SECONDS = 2 * 3600;

    /**
     * @param string $key under `live_event_pill.when.` - starting, in_minutes, in_hours_minutes, in_hours, live,
     *                    next_in_minutes, next_in_hours_minutes, next_in_hours, today
     * @param null|int $nextStart the start ahead (Unix timestamp) for "starts at 18:30", null when none is
     */
    public function __construct(
        public string $state,
        public string $key,
        public null|int $hours = null,
        public null|int $minutes = null,
        public null|int $nextStart = null,
    ) {
    }

    /**
     * Today's live windows of an event, by start: [start, end) as Unix timestamps
     *
     * @param list<LiveEventRoundTime> $rounds every timed round of the event (any day)
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function windowsOn(array $rounds, DateTimeImmutable $now): array
    {
        $starts = array_map(static fn (LiveEventRoundTime $round): int => $round->startsAt, $rounds);
        sort($starts);
        $windows = [];

        foreach ($rounds as $round) {
            $start = $round->startsAt;
            $end = self::endOf($round, $starts);
            $startDay = OccurrenceDates::localDay(new DateTimeImmutable('@' . $start), $round->zone)->format('Y-m-d');
            $isToday = $startDay === OccurrenceDates::localDay($now, $round->zone)->format('Y-m-d');

            // A round of an earlier day still live past midnight (23:00 without a limit = live until 01:00) is today's
            // too until its window ends - then it is gone, not "Today"
            if ($isToday || ($start <= $now->getTimestamp() && $now->getTimestamp() < $end)) {
                $windows[] = [$start, $end];
            }
        }

        usort($windows, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return $windows;
    }

    /**
     * A round's live window ends after its limit, or 2 h after its start without one - at the event's next start when
     * that comes earlier
     *
     * @param list<int> $starts every round's start, sorted
     */
    private static function endOf(LiveEventRoundTime $round, array $starts): int
    {
        $start = $round->startsAt;

        if ($round->minutesLimit !== null && $round->minutesLimit > 0) {
            return $start + $round->minutesLimit * 60;
        }

        $end = $start + self::LIVE_WITHOUT_LIMIT_SECONDS;

        foreach ($starts as $nextStart) {
            if ($nextStart > $start) {
                return min($end, $nextStart);
            }
        }

        return $end;
    }

    /**
     * @param list<array{0: int, 1: int}> $windows today's, by start
     */
    public static function of(array $windows, int $now): self
    {
        if ($windows === []) {
            return new self(self::UNKNOWN, 'today');
        }

        $started = false;

        foreach ($windows as [$start, $end]) {
            if ($start <= $now && $now < $end) {
                return new self(self::LIVE, 'live');
            }

            $started = $started || $start <= $now;
        }

        foreach ($windows as [$start]) {
            if ($start > $now) {
                return self::ahead($started ? self::BETWEEN : self::BEFORE, $start, $now);
            }
        }

        return new self(self::AFTER, 'today');
    }

    /**
     * Several events in one pill: Live if one is, else the soonest start ahead in "next in" words, else today
     *
     * @param list<self> $whens each event's at $now
     */
    public static function ofMany(array $whens, int $now): self
    {
        $soonest = null;

        foreach ($whens as $when) {
            if ($when->state === self::LIVE) {
                return new self(self::LIVE, 'live');
            }

            if ($when->nextStart !== null && ($soonest === null || $when->nextStart < $soonest->nextStart)) {
                $soonest = $when;
            }
        }

        if ($soonest === null || $soonest->nextStart === null) {
            return new self(self::AFTER, 'today');
        }

        return self::ahead(self::BETWEEN, $soonest->nextStart, $now);
    }

    /**
     * The dot: a pulsing red one while live, a still coral one before a start, grey for the rest of the day
     */
    public function dot(): string
    {
        return match ($this->state) {
            self::LIVE => self::DOT_LIVE,
            self::BEFORE, self::BETWEEN => self::DOT_UPCOMING,
            default => self::DOT_TODAY,
        };
    }

    /**
     * @return array<string, int>
     */
    public function parameters(): array
    {
        return array_filter(['%hours%' => $this->hours, '%minutes%' => $this->minutes], static fn (null|int $value): bool => $value !== null);
    }

    private static function ahead(string $state, int $start, int $now): self
    {
        $seconds = $start - $now;
        $prefix = $state === self::BETWEEN ? 'next_in_' : 'in_';

        if ($seconds < 60) {
            return new self($state, 'starting', nextStart: $start);
        }

        $minutes = intdiv($seconds + 59, 60);

        if ($minutes < 60) {
            return new self($state, $prefix . 'minutes', minutes: $minutes, nextStart: $start);
        }

        if ($minutes < 180) {
            $rest = $minutes % 60;

            return $rest === 0
                ? new self($state, $prefix . 'hours', hours: intdiv($minutes, 60), nextStart: $start)
                : new self($state, $prefix . 'hours_minutes', hours: intdiv($minutes, 60), minutes: $rest, nextStart: $start);
        }

        return new self($state, $prefix . 'hours', hours: intdiv($minutes + 30, 60), nextStart: $start);
    }
}
