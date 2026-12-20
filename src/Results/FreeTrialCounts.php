<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What became of a group of free trials (all of them, one platform, one place, one month of start). Every trial is in
 * exactly one of inTrial / subscribed / endedWithoutPaying, so the three add up to `started`.
 */
readonly final class FreeTrialCounts
{
    public function __construct(
        public int $started = 0,
        /** Free days not over yet and no subscription yet */
        public int $inTrial = 0,
        /** Started a subscription - during the free days or any time after; once, even if they cancelled later */
        public int $subscribed = 0,
        /** Of `subscribed`: subscribed before the free days ran out (web trials; an app trial turns paid by itself) */
        public int $subscribedDuringTrial = 0,
        /** Of `subscribed`: still have a living subscription today */
        public int $stillSubscribed = 0,
        /** Free days over, never subscribed */
        public int $endedWithoutPaying = 0,
    ) {
    }

    public function plus(self $other): self
    {
        return new self(
            started: $this->started + $other->started,
            inTrial: $this->inTrial + $other->inTrial,
            subscribed: $this->subscribed + $other->subscribed,
            subscribedDuringTrial: $this->subscribedDuringTrial + $other->subscribedDuringTrial,
            stillSubscribed: $this->stillSubscribed + $other->stillSubscribed,
            endedWithoutPaying: $this->endedWithoutPaying + $other->endedWithoutPaying,
        );
    }

    /**
     * Subscribed out of the trials that are decided (subscribed or ended) - trials still running are left out, they
     * would only pull the rate down while they run.
     */
    public function conversionPercent(): null|float
    {
        $decided = $this->subscribed + $this->endedWithoutPaying;

        return $decided > 0 ? round($this->subscribed / $decided * 100, 1) : null;
    }
}
