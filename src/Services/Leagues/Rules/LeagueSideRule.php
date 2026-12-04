<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use SpeedPuzzling\Web\Results\League\LeagueGroupTable;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Rule family `sides` (J16, J20): how the sides (league groups) of one division score, from the division table
 * (computed before hidden rows drop - it names nobody).
 */
#[AutoconfigureTag]
interface LeagueSideRule extends LeagueRule
{
    public const string FAMILY = 'sides';

    /**
     * @param array<string, string> $sideOfTeam team id => its side id (teams without a side left out)
     * @param list<string> $sideIds the league's sides in order
     * @param array<string, mixed> $params
     */
    public function sides(LeagueTable $table, array $sideOfTeam, array $sideIds, bool $lowerIsBetter, array $params): LeagueGroupTable;
}
