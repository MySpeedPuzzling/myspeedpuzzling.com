<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The registered LeagueOverallRule strategies by key.
 *
 * @extends LeagueRuleRegistry<LeagueOverallRule>
 */
readonly final class LeagueOverallRules extends LeagueRuleRegistry
{
    /**
     * @param iterable<LeagueOverallRule> $rules
     */
    public function __construct(
        #[AutowireIterator(LeagueOverallRule::class)]
        iterable $rules,
    ) {
        parent::__construct($rules);
    }

    public function family(): string
    {
        return LeagueOverallRule::FAMILY;
    }
}
