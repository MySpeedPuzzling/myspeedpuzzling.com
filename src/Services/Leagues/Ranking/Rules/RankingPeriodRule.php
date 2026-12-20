<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking\Rules;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule;
use SpeedPuzzling\Web\Value\League\Ranking\RankingRules;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Rule family `period` of a ranking over time (docs/features/leagues/ranking.md): from which day an event counts. A season
 * never offers it - RankingRuleBook alone reads the family.
 */
#[AutoconfigureTag]
interface RankingPeriodRule extends LeagueRule
{
    public const string FAMILY = RankingRules::PERIOD;

    /**
     * The first day that counts on `$today` (midnight, as `$today`); null = every day does.
     *
     * @param array<string, mixed> $params
     */
    public function firstDay(DateTimeImmutable $today, array $params): null|DateTimeImmutable;
}
