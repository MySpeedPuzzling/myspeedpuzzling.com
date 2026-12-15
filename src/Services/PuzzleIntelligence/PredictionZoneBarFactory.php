<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use SpeedPuzzling\Web\Results\PredictionZoneBar;
use SpeedPuzzling\Web\Results\PredictionZoneBarSegment;
use SpeedPuzzling\Web\Services\PredictionWindowFormatter;
use SpeedPuzzling\Web\Value\PredictionZone;
use SpeedPuzzling\Web\Value\PredictionZones;

/**
 * Draws PredictionZones as a bar. Every zone has a fixed share of the width, not its share of the minutes: the names and
 * the range in the box then always fit at 320 px, whatever the prediction. The time keeps its place inside its own zone,
 * clear of the box's round ends; a zone that is left out gives its room to the others.
 */
readonly final class PredictionZoneBarFactory
{
    /** The dot never sits on the very edge */
    public const float DOT_MIN = 3.0;
    public const float DOT_MAX = 97.0;

    /** An open zone (Wow, Long) spans this share of the closed ones' length; a time further out sits at its end */
    public const float OPEN_ZONE_SHARE = 0.5;

    /** The part of a zone the time uses: the box is round at both ends, and the zone after it starts under its curve */
    private const array BOX_INSET = [0.10, 0.90];
    private const array AFTER_BOX_INSET = [0.15, 0.90];

    public function __construct(
        private PredictionWindowFormatter $formatter,
    ) {
    }

    public function create(PredictionZones $zones, null|int $timeSeconds = null): PredictionZoneBar
    {
        $list = $zones->zones();
        $total = 0;

        foreach ($list as $entry) {
            $total += self::share($entry['zone']);
        }

        $lines = $zones->lines();
        $labels = $this->formatter->labels($zones);
        // Under the bar every number has its unit
        $unit = (string) strrchr($labels[array_key_last($labels)], ' ');
        $open = max(1, (int) round((max($lines) - min($lines)) * self::OPEN_ZONE_SHARE));
        $timeZone = $timeSeconds !== null ? $zones->zoneOf($timeSeconds) : null;

        $segments = [];
        $dot = null;
        $left = 0.0;
        $start = null;

        foreach ($list as $index => $entry) {
            $width = self::share($entry['zone']) / $total * 100;
            $segments[] = new PredictionZoneBarSegment(
                zone: $entry['zone'],
                left: round($left, 2),
                width: round($width, 2),
                endLabel: $labels[$index] ?? null,
            );

            if ($timeSeconds !== null && $entry['zone'] === $timeZone) {
                $from = $start ?? max(0, (int) $entry['end'] - $open);
                $to = $entry['end'] ?? $from + $open;
                $inside = max(0.0, min(1.0, ($timeSeconds - $from) / max(1, $to - $from)));
                [$first, $last] = match ($entry['zone']) {
                    PredictionZone::Pace => self::BOX_INSET,
                    PredictionZone::Within => self::AFTER_BOX_INSET,
                    default => [0.0, 1.0],
                };
                $inside = $first + $inside * ($last - $first);
                $dot = round(max(self::DOT_MIN, min(self::DOT_MAX, $left + $inside * $width)), 2);
            }

            $left += $width;
            $start = $entry['end'];
        }

        return new PredictionZoneBar(
            segments: $segments,
            range: $this->formatter->compact($zones->window, $zones),
            fastLimit: $zones->wowUnder !== null ? $labels[0] . $unit : null,
            slowLimit: $zones->withinUntil !== null ? $labels[array_key_last($labels)] : null,
            dot: $dot,
            dotIsOnPaceOrFaster: $timeZone?->isOnPaceOrFaster() ?? false,
        );
    }

    private static function share(PredictionZone $zone): int
    {
        return match ($zone) {
            PredictionZone::Wow => 17,
            PredictionZone::Great => 17,
            PredictionZone::Pace => 46,
            PredictionZone::Within => 12,
            PredictionZone::Long => 8,
        };
    }
}
