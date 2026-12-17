<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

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
    case Published = 'published';

    public static function of(bool $published, bool $started, int $entries, int $withResult): self
    {
        return match (true) {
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
        return $this === self::ToEnter || $this === self::Partly || $this === self::Entered;
    }
}
