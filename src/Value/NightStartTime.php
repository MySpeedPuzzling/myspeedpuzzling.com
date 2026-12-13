<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A round's start typed between 0:00 and 6:59 - the organiser is asked to double-check it (an afternoon start typed as
 * 2:00 instead of 14:00, Canadian Jigsaw Puzzle Association 2026-12-12). Only a nudge: night starts are real (24-hour
 * marathons, other continents), nothing is ever refused. The time is the last "H:MM" of the value, so "2:00",
 * "02:00", "2026-12-14T02:00" and "14.12.2026 02:00" all read as 2:00.
 *
 * The browser's twin is nightStart() in assets/start_time_hint.js - both read tests/fixtures/start-time-hint-cases.json
 * (NightStartTimeTest, StartTimeHintScriptTest).
 */
final readonly class NightStartTime
{
    public const int LAST_NIGHT_HOUR = 6;

    private function __construct(
        /** As shown in the question: "2:00", "0:30" */
        public string $time,
        /** The same time on a 12-hour clock, without AM/PM: "2", "2:30", "12:30" for 0:30 */
        public string $hour12,
        /** The afternoon time it may have meant, on the 24-hour clock: "14:00", "12:30" for 0:30 */
        public string $afternoon,
    ) {
    }

    public static function of(null|string $value): null|self
    {
        if ($value === null || preg_match_all('/(?<!\d)(\d{1,2}):(\d{2})(?!\d)/', $value, $matches, PREG_SET_ORDER) === 0) {
            return null;
        }

        $last = end($matches);

        if ($last === false) {
            return null;
        }

        $hour = (int) $last[1];
        $minutes = $last[2];

        if ($hour > self::LAST_NIGHT_HOUR || (int) $minutes > 59) {
            return null;
        }

        $hour12 = $hour === 0 ? 12 : $hour;

        return new self(
            time: $hour . ':' . $minutes,
            hour12: $minutes === '00' ? (string) $hour12 : $hour12 . ':' . $minutes,
            afternoon: ($hour === 0 ? 12 : $hour + 12) . ':' . $minutes,
        );
    }
}
