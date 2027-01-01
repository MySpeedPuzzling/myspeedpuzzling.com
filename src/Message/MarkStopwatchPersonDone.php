<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;

/**
 * The owner's phone stops somebody who has no clock of their own, or takes that back
 */
readonly final class MarkStopwatchPersonDone
{
    public function __construct(
        public UuidInterface $stopwatchId,
        public string $userId,
        public string $personId,
        // What the phone showed since the common start at the tap, null = they still puzzle after all
        public null|int $doneAfterMilliseconds,
    ) {
    }
}
