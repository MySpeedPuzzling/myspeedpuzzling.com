<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A host used the time of a message to the hosts ("Use this time", venue-parts.md §2) - nothing is saved but that
 */
readonly final class MarkOnlineMessageRead
{
    public function __construct(
        public string $roundId,
        public string $messageId,
        public string $hostPlayerId,
    ) {
    }
}
