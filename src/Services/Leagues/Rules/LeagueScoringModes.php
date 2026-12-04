<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The registered LeagueScoringMode strategies by key.
 *
 * @extends LeagueRuleRegistry<LeagueScoringMode>
 */
readonly final class LeagueScoringModes extends LeagueRuleRegistry
{
    /**
     * @param iterable<LeagueScoringMode> $rules
     */
    public function __construct(
        #[AutowireIterator(LeagueScoringMode::class)]
        iterable $rules,
    ) {
        parent::__construct($rules);
    }

    public function family(): string
    {
        return LeagueScoringMode::FAMILY;
    }
}
