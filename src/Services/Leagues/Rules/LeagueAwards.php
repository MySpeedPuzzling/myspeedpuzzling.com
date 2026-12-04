<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The registered LeagueAward strategies by key.
 *
 * @extends LeagueRuleRegistry<LeagueAward>
 */
readonly final class LeagueAwards extends LeagueRuleRegistry
{
    /**
     * @param iterable<LeagueAward> $rules
     */
    public function __construct(
        #[AutowireIterator(LeagueAward::class)]
        iterable $rules,
    ) {
        parent::__construct($rules);
    }

    public function family(): string
    {
        return LeagueAward::FAMILY;
    }
}
