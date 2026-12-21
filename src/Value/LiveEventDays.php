<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The days an event happens on for "Your event is live" (docs/features/live-event-shortcut.md): whole days, 00:00-24:00
 * in the event's own zone.
 *
 * - With rounds whose day is known: the days its rounds start, each read in its round's own zone (RoundTimezone) - a
 *   Friday and a Sunday round make Friday and Sunday, not Saturday (unlike the events page's occurrences, which span a
 *   weekend as one session).
 * - Without: every day from date_from to date_to (either alone = that one day), read in the zone of the event's country
 *   (else its series', else the assumed one). A declared span longer than OccurrenceDates::LONG_SPAN_DAYS is no event
 *   day at all: the events page calls it ongoing, never live, and a pill every day for months would be noise.
 *
 * Days are 'Y-m-d' strings in the event's (or the round's) zone.
 */
readonly final class LiveEventDays
{
    /**
     * @param list<array{zone: string, from: string, to: string}> $spans
     */
    private function __construct(
        public array $spans,
    ) {
    }

    /**
     * @param list<array{zone: string, day: string}> $roundDays
     */
    public static function ofRoundDays(array $roundDays): self
    {
        $spans = [];

        foreach ($roundDays as $roundDay) {
            $spans[$roundDay['zone'] . '|' . $roundDay['day']] = ['zone' => $roundDay['zone'], 'from' => $roundDay['day'], 'to' => $roundDay['day']];
        }

        return new self(array_values($spans));
    }

    /**
     * @param null|string $dateFrom 'Y-m-d'
     * @param null|string $dateTo 'Y-m-d'
     */
    public static function ofDeclaredSpan(null|string $dateFrom, null|string $dateTo, string $zone): self
    {
        $from = $dateFrom ?? $dateTo;
        $to = $dateTo ?? $dateFrom;

        if ($from === null || $to === null) {
            return new self([]);
        }

        if ($to < $from) {
            $to = $from;
        }

        $length = (int) new DateTimeImmutable($from)->diff(new DateTimeImmutable($to))->days;

        if ($length > OccurrenceDates::LONG_SPAN_DAYS) {
            return new self([]);
        }

        return new self([['zone' => $zone, 'from' => $from, 'to' => $to]]);
    }

    /**
     * The event's day $now falls on ('Y-m-d' in the event's zone), null when it is no event day
     */
    public function dayOf(DateTimeImmutable $now): null|string
    {
        foreach ($this->spans as $span) {
            $today = OccurrenceDates::localDay($now, $span['zone'])->format('Y-m-d');

            if ($today >= $span['from'] && $today <= $span['to']) {
                return $today;
            }
        }

        return null;
    }

    /**
     * When the event day $now falls on is over (its next midnight in the span's zone, Unix seconds; rounds in several
     * zones: the latest of their midnights), null when it is no event day - the browser takes the pill away then (a
     * round live past midnight keeps it longer, LiveEventShortcuts)
     */
    public function dayEndOf(DateTimeImmutable $now): null|int
    {
        $end = null;

        foreach ($this->spans as $span) {
            $day = OccurrenceDates::localDay($now, $span['zone'])->format('Y-m-d');

            if ($day >= $span['from'] && $day <= $span['to']) {
                $end = max($end ?? 0, new DateTimeImmutable($day . ' 00:00:00', new DateTimeZone($span['zone']))->modify('+1 day')->getTimestamp());
            }
        }

        return $end;
    }
}
