<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * A round whose day is not known yet (CompetitionRound::$dayKnown = false - a league night at a place where "the day
 * changes", docs/features/leagues/README.md "A night whose day is not known yet"): it is played on one of the 7 days
 * from its stored start, which is the first of them at the place's time. Pages say "Week of …", never that first day.
 *
 * Everything driven by the clock (a secret puzzle's automatic reveal, "the night has started", "the night is over",
 * hidden results released at the start) reads the latest start instead: the last of the 7 days at the same time - the
 * stored start + 144 hours (an hour off across a clock change in that week, on purpose: one rule in PHP and SQL).
 * Days and order (series edition days, solving-time matching, sorting) keep the stored start: the lower bound.
 */
final readonly class RoundDay
{
    public const int DAYS_OF_WEEK = 7;

    private const int LAST_DAY_HOURS = 144;

    public static function latestStart(DateTimeImmutable $startsAt, bool $dayKnown): DateTimeImmutable
    {
        return $dayKnown ? $startsAt : $startsAt->modify(sprintf('+%d hours', self::LAST_DAY_HOURS));
    }

    /**
     * latestStart() of a competition_round row as SQL - $roundAlias must be a real competition_round row
     */
    public static function sqlLatestStart(string $roundAlias): string
    {
        return sprintf("(CASE WHEN %1\$s.day_known THEN %1\$s.starts_at ELSE %1\$s.starts_at + interval '%2\$d hours' END)", $roundAlias, self::LAST_DAY_HOURS);
    }
}
