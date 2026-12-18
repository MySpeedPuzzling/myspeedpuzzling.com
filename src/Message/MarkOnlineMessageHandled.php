<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Handled" on a message to the hosts in the control room (venue-parts.md §2)
 */
readonly final class MarkOnlineMessageHandled
{
    public function __construct(
        public string $roundId,
        public string $messageId,
        public string $hostPlayerId,
    ) {
    }
}
