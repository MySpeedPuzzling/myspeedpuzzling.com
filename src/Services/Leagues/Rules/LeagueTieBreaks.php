<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The registered LeagueTieBreak strategies by key.
 *
 * @extends LeagueRuleRegistry<LeagueTieBreak>
 */
readonly final class LeagueTieBreaks extends LeagueRuleRegistry
{
    /**
     * @param iterable<LeagueTieBreak> $rules
     */
    public function __construct(
        #[AutowireIterator(LeagueTieBreak::class)]
        iterable $rules,
    ) {
        parent::__construct($rules);
    }

    public function family(): string
    {
        return LeagueTieBreak::FAMILY;
    }
}
