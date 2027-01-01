<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a pair/team time being typed is compared with (Services\SuspiciousTimes\GroupTimeExpectation) - the facts the scan
 * reads from the stored prediction. SuspicionInput says what each of them does.
 */
readonly final class SuspicionGroupExpectation
{
    public function __construct(
        // Null = no prediction is possible for these people or this solve
        public null|int $predictedSeconds,
        public bool $earlierRaisedSlow,
        public bool $otherLineUpsAsFast,
    ) {
    }
}
