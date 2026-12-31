<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;

readonly final class RemoveStopwatchPerson
{
    public function __construct(
        public UuidInterface $stopwatchId,
        public string $userId,
        public string $personId,
    ) {
    }
}
