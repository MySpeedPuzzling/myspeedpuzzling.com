<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use LogicException;
use SpeedPuzzling\Web\Value\PredictionZone;

/**
 * The drawn bar (templates/insights/estimate/_range_bar.html.twig, PredictionZoneBarFactory): the zones, our prediction as
 * the white box on them (the Pace segment) and the time as a flag. Positions are percent of the bar's width.
 */
final readonly class PredictionZoneBar
{
    /**
     * @param non-empty-list<PredictionZoneBarSegment> $segments
     */
    public function __construct(
        public array $segments,
        // What the box says: "53–58 min", "1:50–2:02 h"
        public string $range,
        // Where Wow starts ("under 50 min") and the wider range ends ("up to 62 min"); null = that zone is left out
        public null|string $fastLimit,
        public null|string $slowLimit,
        // The time, on the recap; null on the puzzle page
        public null|float $dot,
        // Its colour: mint on the fast side and on pace, calm slate past it - never red
        public bool $dotIsOnPaceOrFaster = false,
    ) {
    }

    /**
     * Where the slow limit's line is: the last zone starts there
     */
    public function slowLimitAt(): float
    {
        return $this->segments[array_key_last($this->segments)]->left;
    }

    /**
     * The other zones are drawn around the box
     */
    public function box(): PredictionZoneBarSegment
    {
        foreach ($this->segments as $segment) {
            if ($segment->zone === PredictionZone::Pace) {
                return $segment;
            }
        }

        throw new LogicException('A bar always has the predicted range.');
    }
}
