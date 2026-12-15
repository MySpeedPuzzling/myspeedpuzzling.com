<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * A one-time event its organiser may move into a series (GetMovableEvents)
 */
readonly final class MovableEvent
{
    public function __construct(
        public string $competitionId,
        public string $name,
        // Its first day, else its first round's
        public null|DateTimeImmutable $date,
        public int $roundsCount,
        public bool $isDraft,
    ) {
    }
}
