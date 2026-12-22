<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\OnlineRoundPhase;
use SpeedPuzzling\Web\Value\OnlineTimingAvailability;

/**
 * One round of an event on its "Online timing" page (OnlineTimingRounds).
 */
readonly final class OnlineTimingRound
{
    public function __construct(
        public EventRound $round,
        public OnlineRoundPhase $phase,
        public OnlineTimingAvailability $availability,
        // Finishes and reported pieces of the current run nobody has confirmed - the number on "Review"
        public int $toConfirm,
        // People going to the event who are not entered in the round: only for the next round and for one due with nobody in
        // it, else 0 - a later one often waits for who goes through
        public int $notEntered,
        // Nobody (no pair, no team) is in the round though it is due or its clock counts
        public bool $isEmpty,
        // The page's solid button stands in this row (rounds starting at the same moment share it)
        public bool $isMain,
        // Who finished an earlier round of the day and is not in this one - only for the next round before its start
        public null|OnlineRoundGap $gap = null,
    ) {
    }

    public function isOnline(): bool
    {
        return $this->phase !== OnlineRoundPhase::NotUsed;
    }
}
