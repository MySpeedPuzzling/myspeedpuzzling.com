<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use SpeedPuzzling\Web\Results\StandingRoundScore;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Rule family `scoring` (J20): the week value of a team's best cell, the total over its kept weeks, the direction and
 * whether values compare within a field (the same-puzzle field, else the week field - README "Scoring").
 */
#[AutoconfigureTag]
interface LeagueScoringMode extends LeagueRule
{
    public const string FAMILY = 'scoring';

    /**
     * Times: lower wins; points and percentages: higher wins.
     *
     * @param array<string, mixed> $params
     */
    public function lowerIsBetter(array $params): bool;

    /**
     * Whether the week value compares the cell with its field (points, percent) - the calculator then builds the field.
     *
     * @param array<string, mixed> $params
     */
    public function comparesInField(array $params): bool;

    /**
     * Whether only teams with the required weeks are ranked (time modes); in points/percent modes everyone is.
     *
     * @param array<string, mixed> $params
     */
    public function ranksOnlyComplete(array $params): bool;

    /**
     * The week value of one cell; null = no value (e.g. an unfinished cell in a percent mode).
     *
     * @param list<StandingRoundScore> $field the cell's field, the cell included (empty when comparesInField() is false)
     * @param array<string, mixed> $params
     */
    public function weekValue(StandingRoundScore $cell, array $field, array $params): null|int;

    /**
     * The total of the kept week values.
     *
     * @param list<int> $keptValues
     * @param int $weeksForAverage the divisor of averaging modes: min(N, weeks counted)
     * @param array<string, mixed> $params
     */
    public function total(array $keptValues, int $weeksForAverage, array $params): int;
}
