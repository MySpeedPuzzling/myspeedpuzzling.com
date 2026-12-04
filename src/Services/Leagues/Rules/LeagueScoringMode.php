<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use SpeedPuzzling\Web\Results\League\LeagueTotalContext;
use SpeedPuzzling\Web\Results\StandingRoundScore;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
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
     * The unit of its week values and totals - pages, JSON and API format them by it, never by the key.
     *
     * @param array<string, mixed> $params
     */
    public function valueFormat(array $params): LeagueValueFormat;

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
     * The week value of a missed week - `$missed` = what the missed-week rule made of it (null = no score): time modes
     * score it like a played cell, points and percent modes give 0 (J20 - the calculator never special-cases a mode).
     *
     * @param list<StandingRoundScore> $field the week's field (empty when comparesInField() is false)
     * @param array<string, mixed> $params
     */
    public function missedWeekValue(null|StandingRoundScore $missed, array $field, array $params): null|int;

    /**
     * The total of the kept week values (and whatever else the mode adds, e.g. participation points per week played).
     *
     * @param array<string, mixed> $params
     */
    public function total(LeagueTotalContext $context, array $params): int;
}
