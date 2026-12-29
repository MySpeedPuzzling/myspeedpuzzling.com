<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

use SpeedPuzzling\Web\Value\League\Ranking\RankingMatch;

/**
 * One line of points of a person with what it was for and whether it counts (RankingReader::lines()). `$match` is the
 * organiser's alone - why the line is this person's.
 */
readonly final class RankingLineView
{
    public function __construct(
        public string $id,
        public string $day,
        public int $points,
        public int $events,
        public null|int $place,
        public null|int $fieldSize,
        public bool $unfinished,
        public string $eventName,
        public null|string $roundName,
        public null|string $note,
        public bool $imported,
        public null|string $eventSlug,
        public null|string $seriesSlug,
        public null|string $roundSlug,
        public null|RankingMatch $match,
        public string $recordedName,
        public RankingLineInput $input,
        public null|RankingLineVerdict $verdict = null,
        // The round's result was solved offline (online-competitions/venue-parts.md §7) - read with the line, never stored on it
        public bool $solvedOffline = false,
    ) {
    }

    public function judged(RankingLineVerdict $verdict): self
    {
        return clone($this, ['verdict' => $verdict]);
    }
}
