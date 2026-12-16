<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The dot chart of the result page (docs/features/result-page.md): everybody's best time on the puzzle as dots over a
 * time line, the player's own time as the finish line. Built by RecapFieldBuilder, drawn by result_page/_field.html.twig.
 */
readonly final class RecapField
{
    /**
     * @param list<RecapBoardColumn> $columns
     * @param list<array{seconds: int, left: float}> $ticks `left` in percent
     */
    public function __construct(
        public array $columns,
        // Players one dot stands for: 1 on most puzzles, more where the dots would grow into a tower
        public int $playersPerDot,
        // Dots of the tallest column
        public int $rows,
        // Middle of the player's own column in percent
        public float $own,
        // Slower players right of the line's end
        public int $later,
        public array $ticks,
    ) {
    }
}
