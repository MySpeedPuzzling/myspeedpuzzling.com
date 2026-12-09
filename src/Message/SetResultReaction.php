<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\ReactionKind;

/**
 * Turn applause on a result on or off (docs/features/home-feed/phase-3-reactions-share.md "Write path"). Carries the
 * wanted state, never "toggle": a double tap or a retried request cannot flip it twice. Serialized per result, so two
 * reactions at once see each other's notification row.
 */
readonly final class SetResultReaction implements SerializedByLock
{
    public function __construct(
        public string $playerId,
        public string $solvingTimeId,
        public ReactionKind $kind,
        public bool $on,
    ) {
    }

    public function lockKey(): string
    {
        return 'result-social:' . strtolower($this->solvingTimeId);
    }
}
