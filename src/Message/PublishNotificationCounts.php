<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * The live bell of many players at once (docs/features/notifications.md "Live badge"): a time's followers get their
 * bell rows in one statement - hundreds for the most followed players - so their counts are published on the worker,
 * never in the request that saved the time. Reads and calls the hub only: outside a transaction.
 */
readonly final class PublishNotificationCounts implements HandledOutsideTransaction
{
    /**
     * @param list<string> $playerIds
     */
    public function __construct(
        public array $playerIds,
    ) {
    }
}
