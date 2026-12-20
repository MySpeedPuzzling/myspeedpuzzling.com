<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use SpeedPuzzling\Web\Results\League\LeagueResolvedRule;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Rule family `overall` (moving-divisions.md Part 3, J20): whether the league has one more table across its divisions,
 * and how it looks. The table itself is the calculator's (LeagueCalculator - every week value is computed once per
 * (week, division), the overall only picks them); a strategy says whether there is one, which weeks of a team it keeps
 * (count()) and its name, tab position and marks. Offered from 2 divisions - with fewer it is no table, the organiser is
 * told (`overall_needs_divisions`).
 */
#[AutoconfigureTag]
interface LeagueOverallRule extends LeagueRule
{
    public const string FAMILY = 'overall';

    /**
     * @param array<string, mixed> $params
     */
    public function makesTable(array $params): bool;

    /**
     * The count rule of the overall table, from the league's (e.g. its own best N and minimum weeks; the drop timing
     * stays the league's). Never a key: the league's count policy validates whatever is changed.
     *
     * @param LeagueResolvedRule<LeagueCountPolicy> $count the league's
     * @param array<string, mixed> $params
     *
     * @return LeagueResolvedRule<LeagueCountPolicy>
     */
    public function count(LeagueResolvedRule $count, array $params): LeagueResolvedRule;

    /**
     * The weeks a team needs for a place in this table when it asks for its own number - null = the league's.
     *
     * @param array<string, mixed> $params
     */
    public function minWeeks(array $params): null|int;

    /**
     * The organiser's name of the table - null = the translated "Overall".
     *
     * @param array<string, mixed> $params
     */
    public function name(array $params): null|string;

    /**
     * Whether its tab comes before the divisions' (else after them).
     *
     * @param array<string, mixed> $params
     */
    public function first(array $params): bool;

    /**
     * Whether each result shows the short mark of the division it was earned in.
     *
     * @param array<string, mixed> $params
     */
    public function marks(array $params): bool;
}
