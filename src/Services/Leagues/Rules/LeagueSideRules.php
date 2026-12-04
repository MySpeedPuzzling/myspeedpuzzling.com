<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The registered LeagueSideRule strategies by key.
 *
 * @extends LeagueRuleRegistry<LeagueSideRule>
 */
readonly final class LeagueSideRules extends LeagueRuleRegistry
{
    /**
     * @param iterable<LeagueSideRule> $rules
     */
    public function __construct(
        #[AutowireIterator(LeagueSideRule::class)]
        iterable $rules,
    ) {
        parent::__construct($rules);
    }

    public function family(): string
    {
        return LeagueSideRule::FAMILY;
    }
}
