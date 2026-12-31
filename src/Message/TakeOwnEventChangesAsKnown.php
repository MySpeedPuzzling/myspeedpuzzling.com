<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Somebody changed events themselves: if they are going too, they need not be told (docs/features/event-changed.md). Sent by
 * OwnEventChanges within the change's own transaction.
 */
readonly final class TakeOwnEventChangesAsKnown
{
    /**
     * @param non-empty-list<string> $competitionIds
     */
    public function __construct(
        public string $playerId,
        public array $competitionIds,
    ) {
    }
}
