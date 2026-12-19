<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Entity\OnlineMessage;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * "Reply" to a puzzler's message to the hosts (venue-parts.md §4 "Moderation", block 1): a message to that person only
 * (`to_one`), read on their phone with the round's messages to everybody - the same `seq` (the round's lock, held until
 * the commit). At most 300 characters. A repeat of the id changes nothing.
 */
readonly final class SendOnlineReply implements SerializedByLock
{
    public function __construct(
        public string $messageId,
        public string $roundId,
        public string $repliedToMessageId,
        public string $text,
        public string $hostPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return OnlineMessage::lockKeyOfRound($this->roundId);
    }
}
