<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Value\PredictionWindow;
use SpeedPuzzling\Web\Value\PredictionZones;

/**
 * The text of a prediction window and of a margin outside it, in the site's compact duration format
 * (PuzzlingTimeFormatter::compactTime(): "45min", "1h 10min", "40s"). A window starting under an hour and ending under
 * 90 min on a minute grid reads in minutes, also past the hour: "57–64 min", "50–70 min" (Jan's wording,
 * docs/features/insights/README.md §3 "Prediction windows"); otherwise in hours: "50min – 2h 20min",
 * "1h 50min – 2h 20min"; the 10-second grid: "30s – 1min".
 */
readonly final class PredictionWindowFormatter
{
    /** Minutes only ("50–70 min") while the high end is under 90 min - beyond that "50min – 2h 20min" reads better next to "~1h 20min" */
    public const int MINUTES_ONLY_BELOW_SECONDS = 5400;

    public function __construct(
        private PuzzlingTimeFormatter $timeFormatter,
    ) {
    }

    /**
     * @param null|bool $minutesOnly the style of the whole card (inMinutes()) - null: this window alone decides
     */
    public function range(PredictionWindow $window, null|bool $minutesOnly = null): string
    {
        return $this->format($window, $minutesOnly ?? self::minutesOnly($window));
    }

    /**
     * One style for everything a card says about its zones - the likely window, the other lines in words, the minutes
     * under the bar: range()'s rule asked of all its lines. Apart, one card read "1h 1min – 1h 9min, up to 75 min".
     */
    public static function inMinutes(PredictionZones $zones): bool
    {
        $lines = $zones->lines();

        return array_all($lines, static fn (int $line): bool => $line % 60 === 0)
            && min($lines) < 3600
            && max($lines) < self::MINUTES_ONLY_BELOW_SECONDS;
    }

    /**
     * Two windows shown together - the 50 % window and the 80 % range of a personal estimate
     * (docs/features/insights/estimates.md): one style for both, minutes only when both qualify. Apart, "1h – 1h 9min"
     * next to "57–74 min" read like two different units.
     *
     * @return array{0: string, 1: string}
     */
    public function ranges(PredictionWindow $window, PredictionWindow $range80): array
    {
        $minutesOnly = self::minutesOnly($window) && self::minutesOnly($range80);

        return [$this->format($window, $minutesOnly), $this->format($range80, $minutesOnly)];
    }

    /**
     * The lines of one zone bar in the card's style, the unit on the last one only - four long labels do not fit a phone:
     * "53", "57", "64", "68 min"; from an hour on "1:40", "1:51", "2:05", "2:10 h"; tiny puzzles on the 10-second grid
     * "0:50", "1:10 min".
     *
     * @return non-empty-list<string>
     */
    public function labels(PredictionZones $zones): array
    {
        [$labels, $unit] = self::clock($zones->lines(), $zones);
        $labels[array_key_last($labels)] .= ' ' . $unit;

        return $labels;
    }

    /**
     * The short form for the white box and the lists, where the range is the number itself: "53–58 min", from an hour on
     * "1:50–2:02 h", tiny puzzles "0:50–1:10 min". In the style of the card's zones when it has them
     */
    public function compact(PredictionWindow $window, null|PredictionZones $zones = null): string
    {
        [$labels, $unit] = self::clock([$window->lowSeconds, $window->highSeconds], $zones ?? PredictionZones::of($window, null));

        return $labels[0] . '–' . $labels[1] . ' ' . $unit;
    }

    /**
     * @param non-empty-list<int> $seconds
     *
     * @return array{0: non-empty-list<string>, 1: string} the numbers and their one unit
     */
    private static function clock(array $seconds, PredictionZones $zones): array
    {
        return match (true) {
            self::inMinutes($zones) => [array_map(static fn (int $line): string => (string) intdiv($line, 60), $seconds), 'min'],
            array_any($zones->lines(), static fn (int $line): bool => $line % 60 !== 0) => [array_map(static fn (int $line): string => sprintf('%d:%02d', intdiv($line, 60), $line % 60), $seconds), 'min'],
            default => [array_map(static fn (int $line): string => sprintf('%d:%02d', intdiv($line, 3600), intdiv($line % 3600, 60)), $seconds), 'h'],
        };
    }

    /**
     * One line of the zones inside a sentence ("Under 57 min is a great time"): "57 min" or "1h 51min", as the card's range
     */
    public function limit(int $seconds, PredictionZones $zones): string
    {
        return self::inMinutes($zones) ? sprintf('%d min', intdiv($seconds, 60)) : $this->timeFormatter->compactTime($seconds);
    }

    /**
     * A measured time as the cards print it ("57:40", "01:09:12")
     */
    public function exact(int $seconds): string
    {
        return $this->timeFormatter->shortTime($seconds);
    }

    /**
     * The same text with every duration and a range in minutes kept in one piece ("2h 10min" and "53–58 min" never break
     * between two lines of a sentence)
     */
    public static function unbroken(string $text): string
    {
        return (string) preg_replace('/(?<=\d)–(?=\d)/u', "–\u{2060}", str_replace(['h ', ' min'], ["h\u{00A0}", "\u{00A0}min"], $text));
    }

    private static function minutesOnly(PredictionWindow $window): bool
    {
        return $window->lowSeconds % 60 === 0
            && $window->highSeconds % 60 === 0
            && $window->lowSeconds < 3600
            && $window->highSeconds < self::MINUTES_ONLY_BELOW_SECONDS;
    }

    private function format(PredictionWindow $window, bool $minutesOnly): string
    {
        if ($minutesOnly) {
            return sprintf('%d–%d min', intdiv($window->lowSeconds, 60), intdiv($window->highSeconds, 60));
        }

        return $this->timeFormatter->compactTime($window->lowSeconds) . ' – ' . $this->timeFormatter->compactTime($window->highSeconds);
    }

    /**
     * A margin (either sign) as a positive duration: seconds under a minute ("20s"), else whole minutes ("3 min",
     * "1h 5min") - a margin is a rough distance, never more precise than the window it is measured from.
     */
    public function margin(int $seconds): string
    {
        $seconds = abs($seconds);

        if ($seconds < 60) {
            return $this->timeFormatter->compactTime($seconds);
        }

        $minutes = (int) round($seconds / 60);

        if ($minutes < 60) {
            return sprintf('%d min', $minutes);
        }

        return $this->timeFormatter->compactTime($minutes * 60);
    }
}
