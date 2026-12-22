<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The registered LeagueEverybodyRule strategies by key.
 *
 * @extends LeagueRuleRegistry<LeagueEverybodyRule>
 */
readonly final class LeagueEverybodyRules extends LeagueRuleRegistry
{
    /**
     * @param iterable<LeagueEverybodyRule> $rules
     */
    public function __construct(
        #[AutowireIterator(LeagueEverybodyRule::class)]
        iterable $rules,
    ) {
        parent::__construct($rules);
    }

    public function family(): string
    {
        return LeagueEverybodyRule::FAMILY;
    }
}
