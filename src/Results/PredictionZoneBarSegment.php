<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PredictionZone;

final readonly class PredictionZoneBarSegment
{
    public function __construct(
        public PredictionZone $zone,
        public float $left,
        public float $width,
        // The line the zone ends at ("57", "68 min"); null for the last, open one
        public null|string $endLabel,
    ) {
    }

    public function end(): float
    {
        return round($this->left + $this->width, 2);
    }
}
