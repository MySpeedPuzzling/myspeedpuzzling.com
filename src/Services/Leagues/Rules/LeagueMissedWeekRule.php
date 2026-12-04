<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use SpeedPuzzling\Web\Results\League\LeagueWeekLimit;
use SpeedPuzzling\Web\Results\StandingRoundScore;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Rule family `missedWeek` (J20): what a counted week is worth for a team that played in the division but not that
 * week.
 */
#[AutoconfigureTag]
interface LeagueMissedWeekRule extends LeagueRule
{
    public const string FAMILY = 'missedWeek';

    /**
     * The score standing in for the missed week (scored by the scoring mode like a played one, never finished); null =
     * no value (the week is simply missing).
     *
     * @param list<StandingRoundScore> $weekField the week's cells of the division
     * @param null|LeagueWeekLimit $limit the week's largest round limit for the division
     * @param array<string, mixed> $params
     */
    public function missedScore(array $weekField, null|LeagueWeekLimit $limit, array $params): null|StandingRoundScore;
}
