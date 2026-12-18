<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Entity\OnlineMessage;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * A host's message to everybody in an online round (venue-parts.md §2 "A host's message"), from the control room:
 * at most 300 characters, no name of anybody. The host's right is checked by the controller (ONLINE_ROUNDS_MANAGE).
 */
readonly final class SendOnlineHostMessage implements SerializedByLock
{
    public function __construct(
        public string $messageId,
        public string $roundId,
        public string $hostPlayerId,
        public string $text,
    ) {
    }

    public function lockKey(): string
    {
        return OnlineMessage::lockKeyOfRound($this->roundId);
    }
}
