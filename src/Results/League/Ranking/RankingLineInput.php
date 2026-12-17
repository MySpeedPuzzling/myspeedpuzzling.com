<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

/**
 * One line of points as the calculator reads it: the day (`Y-m-d`, in the event's own zone), the points in hundredths,
 * how many events it stands for and the event it belongs to (lines of one event share `$eventKey` - the tie-breaks).
 */
readonly final class RankingLineInput
{
    public function __construct(
        public string $id,
        public string $day,
        public int $points,
        public int $events = 1,
        public string $eventKey = '',
    ) {
    }
}
