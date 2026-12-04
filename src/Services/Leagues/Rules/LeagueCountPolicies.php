<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The registered LeagueCountPolicy strategies by key.
 *
 * @extends LeagueRuleRegistry<LeagueCountPolicy>
 */
readonly final class LeagueCountPolicies extends LeagueRuleRegistry
{
    /**
     * @param iterable<LeagueCountPolicy> $rules
     */
    public function __construct(
        #[AutowireIterator(LeagueCountPolicy::class)]
        iterable $rules,
    ) {
        parent::__construct($rules);
    }

    public function family(): string
    {
        return LeagueCountPolicy::FAMILY;
    }
}
