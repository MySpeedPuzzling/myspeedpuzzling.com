<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

/**
 * One line of points as the calculator reads it: the day (`Y-m-d`, in the event's own zone), the points in hundredths,
 * how many events it stands for and the event it belongs to (`$eventKey` shared by the rounds of one event, '' = an event of
 * its own). `$doubleKey` is shared with the lines of another source about the same event - the lowest rank of them counts;
 * `out:…` (RankingDoubles::OUT_*) = the organiser said this event counts from another source: the line counts for nobody.
 */
readonly final class RankingLineInput
{
    public function __construct(
        public string $id,
        public string $day,
        public int $points,
        public int $events = 1,
        public string $eventKey = '',
        public null|string $doubleKey = null,
        public int $doubleRank = 0,
        public bool $imported = false,
    ) {
    }
}
