<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What the same people did before one result, in seconds (Query\GetEarlierTimes)
 */
readonly final class EarlierTimes
{
    public function __construct(
        public null|int $first,
        public null|int $last,
        public null|int $fastestAtSize,
        public int $timesAtSize,
    ) {
    }
}
