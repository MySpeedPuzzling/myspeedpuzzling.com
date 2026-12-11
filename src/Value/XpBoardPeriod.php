<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The periods of the Level (XP) board (docs/features/leaderboards.md "Level this month"): all time ranks the XP in
 * total, this month the XP earned since the 1st (UTC) - a list a newcomer can top in their first busy month.
 */
enum XpBoardPeriod: string
{
    case AllTime = 'all';
    case ThisMonth = 'month';

    public function since(DateTimeImmutable $now): null|DateTimeImmutable
    {
        return match ($this) {
            self::AllTime => null,
            self::ThisMonth => $now->setTimezone(new DateTimeZone('UTC'))->modify('first day of this month')->setTime(0, 0),
        };
    }
}
