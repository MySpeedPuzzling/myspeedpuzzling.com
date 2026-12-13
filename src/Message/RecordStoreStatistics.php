<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\StoreStatistic;

readonly final class RecordStoreStatistics
{
    public function __construct(
        /** @var list<StoreStatistic> */
        public array $statistics,
    ) {
    }
}
