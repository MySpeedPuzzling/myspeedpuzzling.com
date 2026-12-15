<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionZoneBarFactory;
use SpeedPuzzling\Web\Value\PredictionRecordDot;
use SpeedPuzzling\Web\Value\PredictionZone;
use SpeedPuzzling\Web\Value\PredictionZones;

/**
 * The player's own last times on the zones of what we predicted for each of them - the dots inside the recap card's "Why?"
 * (docs/features/insights/prediction-feel.md, decision 14). Every time stands in the zone its own ranges gave it, as its
 * recap showed it. Only predictions stored live, with the solve, count: they are what we said then, not a later
 * reconstruction.
 *
 * Shown from MINIMUM predictions on, and only where at least half of the times were in the range or faster; the count of
 * them is the headline from two thirds on.
 */
readonly final class PredictionTrackRecord
{
    public const int LAST = 30;
    public const int MINIMUM = 10;

    /**
     * @param non-empty-list<PredictionRecordDot> $dots oldest first, the solve of the card last
     */
    private function __construct(
        public array $dots,
        // Under the range (Wow, Great), in it, and past it
        public int $faster,
        public int $inside,
        public int $longer,
        // The highest column of dots
        public int $height,
    ) {
    }

    /**
     * @param list<array{seconds: int, zones: PredictionZones}> $times the solve of the card first, then the earlier ones,
     *                                                                 newest first
     */
    public static function of(array $times): null|self
    {
        $times = array_slice($times, 0, self::LAST);
        $count = count($times);

        if ($count < self::MINIMUM) {
            return null;
        }

        $faster = 0;
        $inside = 0;
        $columns = [];
        $dots = [];

        // Oldest first: this solve lands last, on top of its column
        foreach (array_reverse($times, true) as $position => $time) {
            $zone = $time['zones']->zoneOf($time['seconds']);
            $faster += $zone === PredictionZone::Wow || $zone === PredictionZone::Great ? 1 : 0;
            $inside += $zone === PredictionZone::Pace ? 1 : 0;

            $left = PredictionZoneBarFactory::columnOf($zone, $time['zones']->placeInZone($time['seconds']));
            $row = $columns[(string) $left] ?? 0;
            $columns[(string) $left] = $row + 1;
            $dots[] = new PredictionRecordDot(
                left: $left,
                row: $row,
                longer: !$zone->isOnPaceOrFaster(),
                current: $position === 0,
            );
        }

        if (($faster + $inside) * 2 < $count) {
            return null;
        }

        return new self($dots, $faster, $inside, $count - $faster - $inside, max($columns));
    }

    public function count(): int
    {
        return count($this->dots);
    }

    public function inRangeOrFaster(): int
    {
        return $this->faster + $this->inside;
    }

    /**
     * "22 of your last 30 times were in our range or faster" - only where it is something to be happy about
     */
    public function countsInTitle(): bool
    {
        return $this->inRangeOrFaster() * 3 >= $this->count() * 2;
    }
}
