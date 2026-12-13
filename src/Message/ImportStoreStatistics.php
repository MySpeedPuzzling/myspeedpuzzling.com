<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Reads the stores' reports of the last days - seconds of HTTP, so outside a transaction - and hands the numbers over to
 * RecordStoreStatistics. Returns app => how many numbers it got (null = not configured).
 */
readonly final class ImportStoreStatistics implements HandledOutsideTransaction
{
    public function __construct(
        /** The stores complete a day within a week; a longer reach after an outage (Apple keeps 35 days) */
        public int $days = 10,
    ) {
    }
}
