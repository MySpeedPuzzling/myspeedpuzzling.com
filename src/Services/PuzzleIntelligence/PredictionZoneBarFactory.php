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

        $labels = $this->formatter->labels($zones);
        // Under the bar every number has its unit
        $unit = (string) strrchr($labels[array_key_last($labels)], ' ');
        $timeZone = $timeSeconds !== null ? $zones->zoneOf($timeSeconds) : null;

        $segments = [];
        $dot = null;
        $left = 0.0;

        foreach ($list as $index => $entry) {
            $width = self::share($entry['zone']) / $total * 100;
            $segments[] = new PredictionZoneBarSegment(
                zone: $entry['zone'],
                left: round($left, 2),
                width: round($width, 2),
                endLabel: $labels[$index] ?? null,
            );

            if ($timeSeconds !== null && $entry['zone'] === $timeZone) {
                [$first, $last] = match ($entry['zone']) {
                    PredictionZone::Pace => self::BOX_INSET,
                    PredictionZone::Within => self::AFTER_BOX_INSET,
                    default => [0.0, 1.0],
                };
                $inside = $first + $zones->placeInZone($timeSeconds) * ($last - $first);
                $dot = round(max(self::DOT_MIN, min(self::DOT_MAX, $left + $inside * $width)), 2);
            }

            $left += $width;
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

    /**
     * The bar for many predictions at once, under the dots of "Why?" (PredictionTrackRecord): all five zones, no numbers
     */
    public static function withoutNumbers(): PredictionZoneBar
    {
        return new PredictionZoneBar(
            segments: array_map(static fn (PredictionZone $zone): PredictionZoneBarSegment => new PredictionZoneBarSegment(
                zone: $zone,
                left: self::leftOf($zone),
                width: (float) self::share($zone),
                endLabel: null,
            ), PredictionZone::cases()),
            range: '',
            fastLimit: null,
            slowLimit: null,
            dot: null,
        );
    }

    /**
     * The middle of the column a time stands in on that bar, in percent: every zone has columns of its own, so no dot is
     * ever over a line
     */
    public static function columnOf(PredictionZone $zone, float $placeInZone): float
    {
        $columns = match ($zone) {
            PredictionZone::Wow, PredictionZone::Great => 3,
            PredictionZone::Pace => 8,
            PredictionZone::Within => 2,
            PredictionZone::Long => 1,
        };
        $column = max(0, min($columns - 1, (int) floor($placeInZone * $columns)));

        return round(self::leftOf($zone) + ($column + 0.5) * self::share($zone) / $columns, 2);
    }

    private static function leftOf(PredictionZone $zone): float
    {
        $left = 0.0;

        foreach (PredictionZone::cases() as $before) {
            if ($before === $zone) {
                break;
            }

            $left += self::share($before);
        }

        return $left;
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
