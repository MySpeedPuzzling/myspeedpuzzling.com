<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The awards night waiting for a round, as one column of the statement that reads the round: the round is a night of a
 * league's last week that counts, and a dated week after it never counts and has no night - how the league setup keeps an
 * awards night. Organiser side only: the league's overview and its weeks page say above the nights that publishing them
 * gives the winners away (docs/features/leagues/README.md J17).
 */
final readonly class RoundAwardsNight
{
    /**
     * @param string $round the alias of `competition_round`
     * @param string $league the parameter with the league's id: a night in two leagues waits only for this one's
     */
    public static function sqlDay(string $round, string $league): string
    {
        return <<<SQL
(
    SELECT to_char(MIN(awards.starts_on), 'YYYY-MM-DD')
    FROM league_week_round last_night
    INNER JOIN league_week last_week ON last_week.id = last_night.week_id AND last_week.counts
    INNER JOIN league_week awards ON awards.league_id = last_week.league_id AND awards.position > last_week.position
    WHERE last_night.round_id = {$round}.id
        AND last_week.league_id = {$league}
        AND awards.counts = false
        AND awards.starts_on IS NOT NULL
        AND NOT EXISTS (SELECT 1 FROM league_week_round played WHERE played.week_id = awards.id)
        AND NOT EXISTS (
            SELECT 1 FROM league_week later
            WHERE later.league_id = last_week.league_id AND later.position > last_week.position AND later.counts
        )
)
SQL;
    }

    /**
     * Its day until it has come at the round's place - on that day the results are published
     */
    public static function stillAhead(null|string $day, string $timezone, DateTimeImmutable $now): null|DateTimeImmutable
    {
        if ($day === null || $day <= $now->setTimezone(new DateTimeZone($timezone))->format('Y-m-d')) {
            return null;
        }

        return new DateTimeImmutable($day, new DateTimeZone('UTC'));
    }
}
