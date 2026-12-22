<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\UnofficialResults;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\UnofficialResults\UnofficialResultRules;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * A round that takes unofficial results now (GetUnofficialResultRounds) - its name and its event's, never its puzzle
 */
readonly final class UnofficialResultRound
{
    public function __construct(
        public string $roundId,
        public string $roundName,
        public string $competitionId,
        public string $competitionName,
        public RoundCategory $category,
        public null|int $teamSize,
        public null|int $piecesCount,
        public DateTimeImmutable $closesAt,
        // The round's zone (CompetitionRound::displayTimezone()) - the deadline is said in it, named, with the
        // visitor's own time beside it (event_local_time_controller.js)
        public string $timezone = 'UTC',
        public bool $timezoneAssumed = false,
    ) {
    }

    public function namesAllowed(): int
    {
        return UnofficialResultRules::namesAllowed($this->category, $this->teamSize);
    }
}
