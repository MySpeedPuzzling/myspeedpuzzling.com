<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\ClientDevice;

/**
 * Unrouted (sync) on purpose, like RecordPlayerActivity: ResultEntrySubscriber dispatches it after the response is sent.
 */
readonly final class RecordResultEntry
{
    public function __construct(
        public string $resultId,
        public string $playerId,
        public ClientDevice $device,
    ) {
    }
}
