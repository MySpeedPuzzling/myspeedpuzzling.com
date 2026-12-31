<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\RoundCardClock;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * A round as its card on the lock screen needs it, the same for everybody in it (GetRoundCard)
 */
readonly final class RoundCardFacts
{
    public function __construct(
        public string $roundId,
        public string $competitionId,
        public string $name,
        public null|GeneratedRoundName $generatedName,
        public null|string $slug,
        public RoundCategory $category,
        public null|int $minutesLimit,
        public string $timezone,
        public CompetitionReference $event,
        public bool $isOnline,
        public bool $hasCompetitorPages,
        // LiveResultsBeforePublishing: everybody may see now what the judges entered
        public bool $showsResultsNow,
        // Null = nobody knows when it starts
        public null|RoundCardClock $clock,
        // Entries that did or may still start: people of a solo round, else pairs or teams
        public int $entries,
        public int $finished,
    ) {
    }
}
