<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking\Rules;

use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleRegistry;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The registered RankingPeriodRule strategies by key.
 *
 * @extends LeagueRuleRegistry<RankingPeriodRule>
 */
readonly final class RankingPeriods extends LeagueRuleRegistry
{
    /**
     * @param iterable<RankingPeriodRule> $rules
     */
    public function __construct(
        #[AutowireIterator(RankingPeriodRule::class)]
        iterable $rules,
    ) {
        parent::__construct($rules);
    }

    public function family(): string
    {
        return RankingPeriodRule::FAMILY;
    }
}
