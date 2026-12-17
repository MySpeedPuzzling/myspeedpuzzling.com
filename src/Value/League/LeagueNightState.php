<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use DateTimeImmutable;

/**
 * Where a night of a league stands for its organiser - what the manage pages show beside it
 * (`league_manage.night.state.<value>`).
 */
enum LeagueNightState: string
{
    // Has not started yet
    case Upcoming = 'upcoming';
    // Started and nothing is entered
    case ToEnter = 'to_enter';
    // Some results are in
    case Partly = 'partly';
    // Every result is in, not published yet
    case Entered = 'entered';
    // Public, and somebody still has no result: the one time to enter is easily forgotten once the list is out
    case Incomplete = 'incomplete';
    case Published = 'published';

    // A published night asks for its missing times this long - later they are people who never came
    private const int ASKS_FOR_MISSING_DAYS = 14;

    /**
     * @param string $day the night's local day, `$today` the same there now (Y-m-d)
     */
    public static function of(bool $published, bool $started, int $entries, int $withResult, string $day, string $today): self
    {
        return match (true) {
            $published && $withResult < $entries && $day >= new DateTimeImmutable($today)->modify(sprintf('-%d days', self::ASKS_FOR_MISSING_DAYS))->format('Y-m-d') => self::Incomplete,
            $published => self::Published,
            $withResult > 0 && $withResult >= $entries => self::Entered,
            $withResult > 0 => self::Partly,
            $started => self::ToEnter,
            default => self::Upcoming,
        };
    }

    /**
     * The organiser has something to do with it now.
     */
    public function needsWork(): bool
    {
        return $this === self::ToEnter || $this === self::Partly || $this === self::Entered || $this === self::Incomplete;
    }
}
