<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * StageMeetingRemoval::tidy() for the round's day, planned (`async`, delayed) for the moment a scheduled start makes its
 * guests count as solving - standing ends by the clock alone then, with no request to notice it (venue-parts.md §3 "As
 * built: S"). Outside any transaction: a RealtimeKit call per person who leaves.
 */
readonly final class TidyStageMeeting implements HandledOutsideTransaction
{
    public function __construct(
        public string $roundId,
    ) {
    }
}
