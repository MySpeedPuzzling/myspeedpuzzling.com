<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\ReactionKind;

/**
 * Turn a reaction on a result on or off (docs/features/home-feed/phase-3-reactions-share.md "Write path"). Carries the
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
        // ♡ Undo: the wishlist entry comes back with the value it had (null = a new entry from ♡, true)
        public null|bool $removeOnCollectionAdd = null,
        // ♡ Undo: the `want` reaction comes back only when the removed entry had one on this result
        public bool $withWantReaction = true,
    ) {
    }

    public function lockKey(): string
    {
        return 'result-social:' . strtolower($this->solvingTimeId);
    }
}
