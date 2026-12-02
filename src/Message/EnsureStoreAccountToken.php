<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Stores the player's store account token (H §10.1) before a page hands it to the app's purchase flow - idempotent.
 */
readonly final class EnsureStoreAccountToken
{
    public function __construct(
        public string $playerId,
    ) {
    }
}
