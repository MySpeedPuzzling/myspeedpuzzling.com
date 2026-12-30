<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\FirstMessageRefusal;

readonly final class RefusedFirstMessage
{
    public function __construct(
        public FirstMessageRefusal $reason,
        // Where the two can go on, only with FirstMessageRefusal::hasConversation()
        public null|string $conversationId = null,
    ) {
    }
}
