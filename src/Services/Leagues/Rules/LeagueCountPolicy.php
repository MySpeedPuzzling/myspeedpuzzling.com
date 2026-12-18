<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Translation\TranslatableMessage;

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

    /**
     * Whether a night a pair/team played with a substitute counts for it (README "Who played") - false = it is left out
     * as if the team missed that week (the missed-week rule applies). The substitute is the result's own mark or the
     * league's "Played with a substitute" link/override - one meaning.
     *
     * @param array<string, mixed> $params
     */
    public function substituteNightCounts(array $params): bool;

    /**
     * The short chip on the public page for a division's season of `$counting` weeks (e.g. "Best 5 of 6 weeks").
     *
     * @param array<string, mixed> $params
     */
    public function summary(array $params, int $counting): TranslatableMessage;

    /**
     * The public page's "How scoring works" in plain words for a season of `$counting` weeks - which weeks count and
     * when the others are dropped.
     *
     * @param array<string, mixed> $params
     */
    public function describe(array $params, int $counting): TranslatableMessage;

    /**
     * explain() for a season of `$counting` weeks - with its total ("The best 6 of 7 weeks count - …"), as the wizard's
     * review and the settings say it.
     *
     * @param array<string, mixed> $params
     */
    public function explainSeason(array $params, int $counting): TranslatableMessage;
}
