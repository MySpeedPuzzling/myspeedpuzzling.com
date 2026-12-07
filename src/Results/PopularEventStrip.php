<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One card of "At events this week": the event or series, its counted players this week (over the puzzles the view may
 * show) and its puzzles by players.
 */
readonly final class PopularEventStrip
{
    /**
     * @param list<PopularStripPuzzle> $puzzles
     */
    public function __construct(
        public PopularEvent $event,
        public int $players,
        public array $puzzles,
    ) {
    }
}
