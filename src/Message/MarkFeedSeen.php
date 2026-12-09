<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;

/**
 * The newest card the player saw on Home, sent when they leave it (D20) - only ever forward
 */
readonly final class MarkFeedSeen
{
    public function __construct(
        public string $playerId,
        public DateTimeImmutable $seenUntil,
    ) {
    }
}
