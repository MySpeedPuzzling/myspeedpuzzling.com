<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * People who finished an earlier round of the day and are not in this one (GetFinishersMissingFromRounds) - the line
 * "3 people who finished Solo 1 are not in Pairs 1 · Add them" of the next round on the Online timing page
 */
readonly final class OnlineRoundGap
{
    public function __construct(
        public int $count,
        // The earlier round they finished - null when they come from several
        public null|string $fromRound,
    ) {
    }
}
