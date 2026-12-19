<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Entity\LeagueWeek;
use SpeedPuzzling\Web\Value\League\LeagueWeekRoundSetting;

/**
 * Where LeagueNightPlacement puts a night: the setting to save (`makeUp` decided) and its week - `newWeek` = a week the
 * placement starts (not saved yet).
 */
final readonly class LeagueNightPlaced
{
    public function __construct(
        public LeagueWeekRoundSetting $round,
        public LeagueWeek $week,
        public bool $newWeek,
    ) {
    }
}
