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
 * the minutes under the lines then never overlap at 320 px, whatever the prediction. The dot keeps its place inside its
 * own zone; a zone that is left out gives its room to the others.
 */
readonly final class PredictionZoneBarFactory
{
    /** The dot never sits on the very edge */
    public const float DOT_MIN = 3.0;
    public const float DOT_MAX = 97.0;

    /** An open zone (Wow, Long) spans this share of the closed ones' length; a time further out sits at its end */
    public const float OPEN_ZONE_SHARE = 0.5;

    public function __construct(
        private PredictionWindowFormatter $formatter,
    ) {
    }

    public function create(PredictionZones $zones, null|int $timeSeconds = null): PredictionZoneBar
    {
        $list = $zones->zones();
        $ends = [];
        $total = 0;

        foreach ($list as $entry) {
            $total += self::share($entry['zone']);

            if ($entry['end'] !== null) {
                $ends[] = $entry['end'];
            }
        }

        $labels = $this->formatter->labels($ends);
        // Every prediction has the lines of its likely window
        $open = $ends !== [] ? max(1, (int) round((max($ends) - min($ends)) * self::OPEN_ZONE_SHARE)) : 1;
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
                $dot = round(max(self::DOT_MIN, min(self::DOT_MAX, $left + $inside * $width)), 2);
            }

            $left += $width;
            $start = $entry['end'];
        }

        return new PredictionZoneBar($segments, $dot, $timeZone?->isOnPaceOrFaster() ?? false);
    }

    private static function share(PredictionZone $zone): int
    {
        return match ($zone) {
            PredictionZone::Wow => 18,
            PredictionZone::Great => 20,
            PredictionZone::Pace => 30,
            PredictionZone::Within => 18,
            PredictionZone::Long => 14,
        };
    }
}
