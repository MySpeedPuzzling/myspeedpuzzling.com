<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * Undo of RemovePlayerFromFavorites.
 */
readonly final class PutFavoritePlayerBack implements SerializedByLock
{
    public function __construct(
        public string $playerId,
        public string $favoritePlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return 'favorite-players-' . strtolower($this->playerId);
    }
}
