<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\Competition;

/**
 * An open program link (ProgramAccess::open()): the event, the day the page shows and the link's stored hash - never
 * the link itself
 */
final readonly class BroadcastProgram
{
    public function __construct(
        public Competition $competition,
        public LoungeDay $day,
        public string $tokenHash,
        public \DateTimeImmutable $broadcastEnabledAt,
    ) {
    }

    public function competitionId(): string
    {
        return strtolower($this->competition->id->toString());
    }
}
