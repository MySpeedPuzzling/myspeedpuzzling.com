<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;

/**
 * The owner shows the code: it is valid for another half an hour
 */
readonly final class ShowStopwatchJoinCode
{
    public function __construct(
        public UuidInterface $stopwatchId,
        public string $userId,
    ) {
    }
}
