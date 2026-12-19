<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A lounge message taken back (venue-parts.md §4 "Chat", "Moderation"): by its writer (`participantId`, their own only,
 * within the event) or by a host (`hostPlayerId`, logged). Open pages drop it on their next read.
 */
readonly final class DeleteOnlineMessage
{
    public function __construct(
        public string $competitionId,
        public string $messageId,
        public null|string $participantId,
        public null|string $hostPlayerId,
    ) {
    }
}
