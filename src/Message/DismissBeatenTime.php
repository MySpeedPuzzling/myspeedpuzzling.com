<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * One "Someone was faster than you" card gone for good (D-beat)
 */
readonly final class DismissBeatenTime
{
    public function __construct(
        public string $playerId,
        public string $feedEventId,
    ) {
    }
}
