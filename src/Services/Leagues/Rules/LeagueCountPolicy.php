<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Rule family `count` (J20, J14): which week values a team keeps and when it is complete - best N, the drop timing,
 * the minimum weeks to be ranked.
 */
#[AutoconfigureTag]
interface LeagueCountPolicy extends LeagueRule
{
    public const string FAMILY = 'count';

    /**
     * How many week scores a team needs to be complete and keeps once `$counted` of the `$counting` weeks are in.
     *
     * @param array<string, mixed> $params
     */
    public function required(int $counted, int $counting, array $params): int;

    /**
     * The fewest weeks played to be ranked at all (0 = no minimum).
     *
     * @param array<string, mixed> $params
     */
    public function minWeeksToRank(array $params): int;
}
