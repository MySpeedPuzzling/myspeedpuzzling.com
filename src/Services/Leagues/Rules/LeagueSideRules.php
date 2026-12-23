<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use SpeedPuzzling\Web\Services\Leagues\Rules\Sides\NoSides;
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

    /**
     * @return list<LeagueSideRule> "not compared" first, then by key
     */
    public function all(): array
    {
        $rules = parent::all();
        usort($rules, static fn (LeagueSideRule $a, LeagueSideRule $b): int => ($b->key() === NoSides::KEY) <=> ($a->key() === NoSides::KEY));

        return $rules;
    }
}
