<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionSeries;
use SpeedPuzzling\Web\Value\SeriesEditionMatchKind;

/**
 * What UnfinishedResultRound settled: the one-time event or edition, its round - and for a series pick the series and
 * how its edition was found (always by its puzzle) - and whether the round was named (chosen).
 *
 * The round's time limit may be unknown (docs/features/competitions-management/unfinished-results-plan.md, "Typed time
 * limit"): the round has none yet, or the event has no round for the puzzle and solo/pair/team at all - then the player
 * types the limit (asksLimit()).
 */
readonly final class UnfinishedResultEvent
{
    public function __construct(
        public Competition $competition,
        // null = the event has no round for the puzzle and solo/pair/team (the limit is typed and kept on the result)
        public null|CompetitionRound $round,
        public null|CompetitionSeries $series,
        public null|SeriesEditionMatchKind $seriesEditionMatch,
        // The round is one the player (Add to my profile) or the API named, kept as their choice (round_chosen)
        public bool $roundChosen = false,
    ) {
    }

    /**
     * The round's time limit - null when it is not known (asksLimit())
     */
    public function minutesLimit(): null|int
    {
        return $this->round?->minutesLimit;
    }

    /**
     * The player types the time limit: no round, or a round without one
     */
    public function asksLimit(): bool
    {
        return $this->minutesLimit() === null;
    }

    /**
     * The limit the result is recorded under: the round's when it has one (a typed value is ignored then), else the
     * typed one - null = none known (UnfinishedResult refuses that)
     */
    public function limitWith(null|int $typedMinutesLimit): null|int
    {
        return $this->minutesLimit() ?? $typedMinutesLimit;
    }
}
