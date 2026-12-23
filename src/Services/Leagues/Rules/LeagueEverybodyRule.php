<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use SpeedPuzzling\Web\Value\League\LeagueRules;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Rule family `everybody` (docs/features/leagues/side-tables.md, J20): whether the league has a table that ranks every
 * team of every division and side against each other, and what its results are worth there. The table is the league's
 * own calculation over one field (LeagueParts) - a strategy only says by which rules. Unlike `overall`, which adds up
 * the points each division gave, here a result's place is its place among everybody of that date.
 */
#[AutoconfigureTag]
interface LeagueEverybodyRule extends LeagueRule
{
    public const string FAMILY = 'everybody';

    /**
     * @param array<string, mixed> $params
     */
    public function makesTable(array $params): bool;

    /**
     * The rules the table is calculated by, from the league's.
     *
     * @param array<string, mixed> $params
     */
    public function rules(LeagueRules $rules, array $params): LeagueRules;

    /**
     * The organiser's name of the table - null = the translated "Everybody".
     *
     * @param array<string, mixed> $params
     */
    public function name(array $params): null|string;

    /**
     * Whether it is the first table people see (else the last one).
     *
     * @param array<string, mixed> $params
     */
    public function first(array $params): bool;
}
