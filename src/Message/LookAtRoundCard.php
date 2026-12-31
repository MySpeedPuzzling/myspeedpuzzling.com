<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * Compare a competition round with what the lock screens were told of it last, tell what changed and plan the next look
 * (docs/features/mobile-apps/lock-screen.md "A round")
 */
readonly final class LookAtRoundCard implements SerializedByLock
{
    /**
     * @param list<string> $remindedPlayerIds who has just been told "Your round starts soon": their card comes with it
     */
    public function __construct(
        public string $roundId,
        // A look planned by the one before, for this moment (seconds since 1970). It does nothing when another one has been
        // planned since. Null = something happened, look now
        public null|int $plannedFor = null,
        public array $remindedPlayerIds = [],
    ) {
    }

    public function lockKey(): string
    {
        return 'round-card-' . strtolower($this->roundId);
    }
}
