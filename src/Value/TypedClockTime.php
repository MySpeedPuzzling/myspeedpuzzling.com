<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A start time as people type it, as the stored "HH:MM": "1800", "18:00", "18.00", "18h30", "6 pm", "6:00 PM", "6pm",
 * "6:30p" (a US short hand), "noon".
 * Without am / pm it is read on the 24-hour clock ("6" = 06:00) and always shown back; null = no time can be read.
 *
 * The browser's twin is typedClockTime() in assets/typed_clock_time.js - both read
 * tests/fixtures/typed-clock-time-cases.json (TypedClockTimeTest, DatePickerScriptTest).
 */
final readonly class TypedClockTime
{
    public static function normalize(null|string $typed): null|string
    {
        // Spaces (a no-break one from a formatted time included) and case never matter
        $value = mb_strtolower((string) preg_replace('/[\s\p{Zs}]+/u', '', (string) $typed));

        if ($value === 'noon') {
            return '12:00';
        }

        if (preg_match('/^(\d{1,2})(?:(?:[:.,h時])?(\d{2})分?|[h時])?(a\.?(?:m\.?)?|p\.?(?:m\.?)?)?$/u', $value, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        $hour = (int) $match[1];
        $minutes = (int) ($match[2] ?? 0);
        $half = $match[3];

        if ($half !== null) {
            if ($hour < 1 || $hour > 12) {
                return null;
            }

            $hour = $hour % 12 + (str_starts_with($half, 'p') ? 12 : 0);
        }

        return $hour > 23 || $minutes > 59 ? null : sprintf('%02d:%02d', $hour, $minutes);
    }
}
