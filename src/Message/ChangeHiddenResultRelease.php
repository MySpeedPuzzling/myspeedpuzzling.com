<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\HiddenUntil;

/**
 * "Change time" of a hidden result - its tracker only; waiting again from then on.
 */
readonly final class ChangeHiddenResultRelease implements SerializedByLock
{
    public function __construct(
        public string $hiddenResultId,
        public string $playerId,
        public HiddenUntil $hiddenUntil,
    ) {
    }

    public function lockKey(): string
    {
        return SaveHiddenResult::lockKeyOf($this->hiddenResultId);
    }
}
