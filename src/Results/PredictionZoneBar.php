<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The drawn zone bar (templates/insights/estimate/_zone_bar.html.twig, PredictionZoneBarFactory). Positions are percent
 * of the bar's width.
 */
final readonly class PredictionZoneBar
{
    /**
     * @param non-empty-list<PredictionZoneBarSegment> $segments
     */
    public function __construct(
        public array $segments,
        // The time, on the recap; null on the puzzle page
        public null|float $dot,
        // Its colour: mint on the fast side and on pace, calm slate past it - never red
        public bool $dotIsOnPaceOrFaster = false,
    ) {
    }
}
