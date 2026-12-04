<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule;

/**
 * One chosen strategy with its validated params, as the calculator receives it (LeagueRulesResolver).
 *
 * @template T of LeagueRule
 */
readonly final class LeagueResolvedRule
{
    /**
     * @param T $rule
     * @param array<string, mixed> $params validated, defaults filled
     */
    public function __construct(
        public LeagueRule $rule,
        public array $params,
    ) {
    }
}
