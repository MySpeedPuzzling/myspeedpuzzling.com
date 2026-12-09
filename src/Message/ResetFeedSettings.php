<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Customize feed back to every default (the hidden players stay hidden - they are a list, not a setting)
 */
readonly final class ResetFeedSettings
{
    public function __construct(
        public string $playerId,
    ) {
    }
}
