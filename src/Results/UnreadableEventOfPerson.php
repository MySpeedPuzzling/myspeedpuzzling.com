<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use Throwable;

/**
 * Something stored of an event or of what this person knows of it cannot be read (docs/features/event-changed.md "When something
 * is wrong"): they are left out, everybody else is not
 */
readonly final class UnreadableEventOfPerson
{
    public function __construct(
        public string $competitionId,
        public null|string $toldId,
        public Throwable $why,
    ) {
    }
}
