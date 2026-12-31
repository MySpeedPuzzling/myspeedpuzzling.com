<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PushEnvironment;

/**
 * An iPhone told where one of its lock screen cards can be reached, or ($cardId null) where a card can be started
 * (docs/features/mobile-apps/lock-screen.md "Tokens"). Two pages of one phone may tell it at once: one after the other.
 */
readonly final class RegisterLiveCardToken implements SerializedByLock
{
    public function __construct(
        public string $playerId,
        public string $installationId,
        public PushEnvironment $environment,
        public null|string $cardId,
        #[\SensitiveParameter]
        public string $token,
        // Of a new secret for the app's own calls; null = the phone keeps the one it has
        #[\SensitiveParameter]
        public null|string $secretHash = null,
    ) {
    }

    public function lockKey(): string
    {
        return 'live_card_token_' . $this->installationId;
    }
}
