<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The write of TellMonthReady for some of its readers - not routed: handled at once, in a transaction of its own.
 *
 * One at a time: a second run beside the first one waits for its commit, and then finds everybody told.
 */
readonly final class TellPortionOfMonthReady implements SerializedByLock
{
    /**
     * @param list<string> $readerIds
     */
    public function __construct(
        public array $readerIds,
    ) {
    }

    public function lockKey(): string
    {
        return 'tell-month-ready';
    }
}
