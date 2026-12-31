<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Results\YearAgoToTell;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The write of TellYearAgo for some of its readers - not routed: handled at once, in a transaction of its own.
 *
 * One at a time: a second run beside the first one waits for its commit, and then finds everybody told.
 */
readonly final class TellPortionOfYearAgo implements SerializedByLock
{
    /**
     * @param list<YearAgoToTell> $readers
     */
    public function __construct(
        public array $readers,
    ) {
    }

    public function lockKey(): string
    {
        return 'tell-year-ago';
    }
}
