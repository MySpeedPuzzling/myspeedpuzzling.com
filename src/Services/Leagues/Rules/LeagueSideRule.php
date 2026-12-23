<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use SpeedPuzzling\Web\Results\League\LeagueGroupTable;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Rule family `sides` (J16, J20): how the sides (league groups) of one division score, from the division table
 * (computed before hidden rows drop - it names nobody). It returns the side rows and `k` only: each side's top 3 is the
 * calculator's (LeagueCalculator::topBySide(), hidden teams skipped).
 */
#[AutoconfigureTag]
interface LeagueSideRule extends LeagueRule
{
    public const string FAMILY = 'sides';

    /**
     * @param array<string, string> $sideOfTeam team id => its side id (teams without a side left out)
     * @param list<string> $sideIds the league's sides in order
     * @param array<string, mixed> $params
     *
     * @return null|LeagueGroupTable null = the sides are not compared
     */
    public function sides(LeagueTable $table, array $sideOfTeam, array $sideIds, bool $lowerIsBetter, array $params): null|LeagueGroupTable;

    /**
     * The unit of the side scores - `$modeFormat` = the scoring mode's (a sum of totals keeps it, weeks won is a count).
     *
     * @param array<string, mixed> $params
     */
    public function valueFormat(LeagueValueFormat $modeFormat, array $params): LeagueValueFormat;
}
