<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How a scheduled round start was asked for (ScheduleRoundStart) - decides whether the handler may move it later when it
 * leaves the phones of an online round less time than ScheduledRoundStart::MINIMUM_LEAD_SECONDS to hear of it
 * (docs/features/online-competitions/start-precision.md).
 */
enum ScheduledStartKind
{
    // "Start in N s" - moved later when the request was slow: everybody sharing one start matters more than the N
    case Countdown;
    // "Start at 19:00:00" on the website - moved later when pressed moments before it; a moment already past is refused
    case Moment;
    // API v1 `starts_at` - the contract is that very moment, never moved
    case ExactMoment;
}
