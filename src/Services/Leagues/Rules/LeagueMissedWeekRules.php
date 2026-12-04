<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The registered LeagueMissedWeekRule strategies by key.
 *
 * @extends LeagueRuleRegistry<LeagueMissedWeekRule>
 */
readonly final class LeagueMissedWeekRules extends LeagueRuleRegistry
{
    /**
     * @param iterable<LeagueMissedWeekRule> $rules
     */
    public function __construct(
        #[AutowireIterator(LeagueMissedWeekRule::class)]
        iterable $rules,
    ) {
        parent::__construct($rules);
    }

    public function family(): string
    {
        return LeagueMissedWeekRule::FAMILY;
    }
}
