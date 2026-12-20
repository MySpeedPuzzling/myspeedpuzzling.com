<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\OnlineSeasonRound;

/**
 * One coming date of a series with its rounds by start (GetSeriesOnlineTiming)
 */
readonly final class SeriesOnlineTimingDate
{
    /**
     * @param list<SeriesOnlineTimingRound> $rounds
     */
    public function __construct(
        public string $competitionId,
        public string $name,
        public bool $isDraft,
        // The local day of its first round, else the date it was given
        public null|DateTimeImmutable $day,
        public bool $dayKnown,
        public array $rounds,
    ) {
    }

    /**
     * Whether a round of it can be set up now
     */
    public function hasFreeRound(): bool
    {
        return array_any($this->rounds, static fn (SeriesOnlineTimingRound $round): bool => $round->state === OnlineSeasonRound::Free);
    }
}
