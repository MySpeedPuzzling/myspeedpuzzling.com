<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\CompetitionRound;

/**
 * Whether "Online timing for all dates" sets a round up, or why it leaves it alone (docs/features/online-competitions/
 * venue-parts.md "As built: season"). The one rule: the page ticks by it (GetSeriesOnlineTiming), the handler decides by it
 * again under the events' locks (SetUpOnlineTimingForRounds).
 */
enum OnlineSeasonRound: string
{
    case Free = 'free';
    // It has its online timing already - its settings are its own
    case InUse = 'in_use';
    // Its clock was set, or its planned start has passed (a round with an unknown day: the last day of its week)
    case Started = 'started';
    case InPersonEvent = 'in_person_event';
    case PickFormat = 'pick_format';
    case NoTimeLimit = 'no_time_limit';

    public static function ofRound(CompetitionRound $round, bool $usesOnlineTiming, DateTimeImmutable $now): self
    {
        return self::of(
            usesOnlineTiming: $usesOnlineTiming,
            clock: RoundClock::fromRound($round, $now),
            lastStart: self::lastStart($round->startsAt, $round->dayKnown, $round->startTimeKnown),
            availability: OnlineTimingAvailability::ofRound($round),
            now: $now,
        );
    }

    /**
     * The last moment the round may still begin: a day without a time is stored at its noon (CompetitionRound::$startTimeKnown)
     */
    public static function lastStart(DateTimeImmutable $startsAt, bool $dayKnown, bool $startTimeKnown): DateTimeImmutable
    {
        $latestStart = RoundDay::latestStart($startsAt, $dayKnown);

        return $startTimeKnown ? $latestStart : $latestStart->modify('+12 hours');
    }

    /**
     * lastStart() of a competition_round row as SQL - $roundAlias must be a real competition_round row
     */
    public static function sqlLastStart(string $roundAlias): string
    {
        return sprintf("(%s + CASE WHEN %s.start_time_known THEN interval '0 hours' ELSE interval '12 hours' END)", RoundDay::sqlLatestStart($roundAlias), $roundAlias);
    }

    public static function of(
        bool $usesOnlineTiming,
        RoundClock $clock,
        DateTimeImmutable $lastStart,
        OnlineTimingAvailability $availability,
        DateTimeImmutable $now,
    ): self {
        return match (true) {
            $usesOnlineTiming => self::InUse,
            $clock->isWaiting() === false || $lastStart <= $now => self::Started,
            default => match ($availability) {
                OnlineTimingAvailability::Available => self::Free,
                OnlineTimingAvailability::InPersonEvent => self::InPersonEvent,
                OnlineTimingAvailability::PickFormat => self::PickFormat,
                OnlineTimingAvailability::NoTimeLimit => self::NoTimeLimit,
            },
        };
    }
}
