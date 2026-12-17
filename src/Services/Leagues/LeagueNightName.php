<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use DateTimeImmutable;
use IntlDateFormatter;

/**
 * What a night's own name says beyond what the manage pages show beside it anyway. Organisers (and the wizard) name
 * nights "Week 1 - Monday - Competitive - Old Mill Taproom" or "10/5/26 Week 1 · Relaxed"; under "Week 1", next to the
 * day, the place and the division nothing of that is left to say. "Friendly evening" stays whole.
 */
final class LeagueNightName
{
    private const array LOCALES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];

    /** @var null|array<int, list<string>> weekday (1-7) => its names, lower case */
    private static null|array $weekdays = null;

    /**
     * @param list<string> $shownBeside the week's name, the event, the place, the divisions, the side …
     */
    public static function beyond(string $name, DateTimeImmutable $day, array $shownBeside): string
    {
        // "Week 3", in whatever language the week is called here; a date; the weekday
        $known = [];

        foreach ($shownBeside as $text) {
            $text = self::normalize($text);

            if ($text !== '') {
                $known[$text] = true;
            }
        }

        $weekdays = self::weekdayNames((int) $day->format('N'));
        // The separators names are put together with: " - ", " – ", " · ", ", ", " | ", ": "
        $parts = preg_split('/\s+[-–—·|\/]\s+|\s*[,:·|]\s+/u', $name) ?: [];
        $kept = [];

        foreach ($parts as $part) {
            $rest = self::normalize($part);
            // "10/5/26", "2026-10-05", "5.10."
            $rest = (string) preg_replace('~(?<!\d)\d{1,4}([./-])\d{1,2}(\1\d{0,4})?(?!\d)~u', ' ', $rest);
            $rest = (string) preg_replace('/(?<!\p{L})(week|wk|týden|woche|semana|semaine)\s*\.?\s*\d{1,2}(?!\d)|第?\d{1,2}週/u', ' ', $rest);

            foreach ([...array_keys($known), ...$weekdays] as $text) {
                $rest = (string) preg_replace('/(?<![\p{L}\d])' . preg_quote((string) $text, '/') . '(?![\p{L}\d])/u', ' ', $rest);
            }

            // Something is left besides joining words and marks: the whole part is kept as it was written
            if (preg_match('/[\p{L}\d]/u', (string) preg_replace('/(?<!\p{L})(the|at|in|night|evening|division)(?!\p{L})/u', ' ', $rest)) === 1) {
                $kept[] = trim($part);
            }
        }

        return count($kept) === count($parts) ? trim($name) : implode(' · ', $kept);
    }

    /**
     * @return list<string>
     */
    private static function weekdayNames(int $weekday): array
    {
        if (self::$weekdays === null) {
            self::$weekdays = [];

            foreach (self::LOCALES as $locale) {
                $formatter = new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', IntlDateFormatter::GREGORIAN, 'EEEE');

                for ($number = 1; $number <= 7; $number++) {
                    // 2024-01-01 was a Monday
                    $text = $formatter->format(new DateTimeImmutable('2024-01-0' . $number . ' 12:00 UTC'));

                    if (is_string($text)) {
                        self::$weekdays[$number][] = mb_strtolower($text);
                    }
                }
            }

            foreach (self::$weekdays as $number => $names) {
                self::$weekdays[$number] = array_values(array_unique($names));
            }
        }

        return self::$weekdays[$weekday] ?? [];
    }

    private static function normalize(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }
}
