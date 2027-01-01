<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Events;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\Stopwatch;

/**
 * Reset or deleted: nothing is left to look at, so the event has all there is to know
 */
readonly final class StopwatchDeleted implements DeleteDomainEvent
{
    public function __construct(
        public UuidInterface $stopwatchId,
        public UuidInterface $playerId,
        public int $laps,
    ) {
    }

    public static function fromEntity(object $entity): static
    {
        if (!$entity instanceof Stopwatch) {
            throw new \InvalidArgumentException('Expected Stopwatch entity');
        }

        return new self($entity->id, $entity->player->id, $entity->lapCount());
    }
}
