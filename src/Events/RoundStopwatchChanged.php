<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Events;

use Ramsey\Uuid\UuidInterface;

/**
 * A round's stopwatch was started, stopped, scheduled, moved, called off or set back. Recorded by the entity, so every way to
 * do it is covered.
 */
readonly final class RoundStopwatchChanged implements DeduplicatedDomainEvent
{
    public function __construct(
        public UuidInterface $roundId,
    ) {
    }

    public function deduplicationKey(): string
    {
        return $this->roundId->toString();
    }
}
