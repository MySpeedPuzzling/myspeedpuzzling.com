<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Events;

use Ramsey\Uuid\UuidInterface;

/**
 * A stopwatch was started, stopped, continued or finished, or has another name or puzzle. Recorded by the entity, so every way to
 * change one is covered; handled at once after the flush (routed sync), while the request still says which phone it was.
 */
readonly final class StopwatchChanged implements DeduplicatedDomainEvent
{
    public function __construct(
        public UuidInterface $stopwatchId,
    ) {
    }

    public function deduplicationKey(): string
    {
        return $this->stopwatchId->toString();
    }
}
