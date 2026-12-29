<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAwards;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicies;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\Everybody\LeagueScoringEverybody;
use SpeedPuzzling\Web\Services\Leagues\Rules\Everybody\NoEverybody;
use SpeedPuzzling\Web\Services\Leagues\Rules\Everybody\OwnPointsEverybody;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueEverybodyRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueOverallRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\Overall\AllResultsOverall;
use SpeedPuzzling\Web\Services\Leagues\Rules\Overall\NoOverall;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleRegistry;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringMode;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringModes;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueSideRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreaks;
use SpeedPuzzling\Web\Value\League\LeagueRules;

/**
 * The rule families of a league by their `league.rules` key, with the strategies registered under each (J20) - what the
 * organiser's settings form lists. Generic on purpose: a new strategy class appears in the form with no change here,
 * in the form type or in its template (LeagueRulesFormTest registers a made-up one).
 */
readonly final class LeagueRuleFamilies
{
    /**
     * The families with one chosen strategy, in the form's order. `overall` (moving-divisions.md Part 3) is in the
     * settings form only from 2 divisions (FROM_TWO_DIVISIONS) - a form without it keeps the stored choice.
     */
    public const array SINGLE = [LeagueRules::SCORING, LeagueRules::COUNT, LeagueRules::MISSED_WEEK, LeagueRules::SIDES, LeagueRules::OVERALL, LeagueRules::EVERYBODY];

    /**
     * The single families the settings form offers only to a league with 2 divisions or more.
     */
    public const array FROM_TWO_DIVISIONS = [LeagueRules::OVERALL];

    /**
     * Whether the settings form offers the family to a league with so many divisions and sides: the overall adds up
     * divisions; the table of everybody (side-tables.md) needs something it reaches across.
     */
    public static function isOffered(string $family, int $divisions, int $sides): bool
    {
        return match ($family) {
            LeagueRules::EVERYBODY => $divisions >= 2 || $sides >= 2,
            default => $divisions >= 2 || !in_array($family, self::FROM_TWO_DIVISIONS, true),
        };
    }

    /**
     * Whether a scoring mode may take the place in the whole round for its points (LeaguePointsFrom::WholeRound,
     * moving-divisions.md Part 7): one that compares results and has params of its own. A time mode knows no place; a mode
     * without params has nothing to choose per division.
     *
     * @param array<string, mixed> $params
     */
    public static function scoresByPlace(LeagueScoringMode $mode, array $params): bool
    {
        return $mode->paramsSchema() !== [] && $mode->comparesInField($params);
    }

    /**
     * The families with a list of strategies switched on (tie-breaks in their order, award lines).
     */
    public const array LISTS = [LeagueRules::TIE_BREAKS, LeagueRules::AWARDS];

    public function __construct(
        private LeagueScoringModes $scoringModes,
        private LeagueCountPolicies $countPolicies,
        private LeagueMissedWeekRules $missedWeekRules,
        private LeagueTieBreaks $tieBreaks,
        private LeagueSideRules $sideRules,
        private LeagueAwards $awards,
        // A default for a hand-made instance (a test with made-up strategies of other families) - the container injects it
        private LeagueOverallRules $overallRules = new LeagueOverallRules([new NoOverall(), new AllResultsOverall()]),
        private LeagueEverybodyRules $everybodyRules = new LeagueEverybodyRules([new NoEverybody(), new OwnPointsEverybody(), new LeagueScoringEverybody()]),
    ) {
    }

    /**
     * @return LeagueRuleRegistry<covariant LeagueRule>
     */
    public function registry(string $family): LeagueRuleRegistry
    {
        return match ($family) {
            LeagueRules::SCORING => $this->scoringModes,
            LeagueRules::COUNT => $this->countPolicies,
            LeagueRules::MISSED_WEEK => $this->missedWeekRules,
            LeagueRules::TIE_BREAKS => $this->tieBreaks,
            LeagueRules::SIDES => $this->sideRules,
            LeagueRules::AWARDS => $this->awards,
            LeagueRules::OVERALL => $this->overallRules,
            LeagueRules::EVERYBODY => $this->everybodyRules,
            default => throw new \InvalidArgumentException(sprintf('No league rule family "%s".', $family)),
        };
    }

    /**
     * @return list<LeagueRule>
     */
    public function strategies(string $family): array
    {
        return $this->registry($family)->all();
    }

    public static function isList(string $family): bool
    {
        return in_array($family, self::LISTS, true);
    }

    /**
     * The key the stored rules choose for a single family - its default when no strategy takes the stored key any more
     * (the page warns `unknown_rule`).
     */
    public function chosenKey(LeagueRules $rules, string $family): string
    {
        $key = match ($family) {
            LeagueRules::SCORING => $rules->scoring->key,
            LeagueRules::COUNT => $rules->count->key,
            LeagueRules::MISSED_WEEK => $rules->missedWeek->key,
            LeagueRules::SIDES => $rules->sides->key,
            LeagueRules::OVERALL => $rules->overall->key,
            LeagueRules::EVERYBODY => $rules->everybody->key,
            default => throw new \InvalidArgumentException(sprintf('No single league rule family "%s".', $family)),
        };

        if ($this->registry($family)->has($key)) {
            return $key;
        }

        return match ($family) {
            LeagueRules::SCORING => LeagueRules::DEFAULT_SCORING,
            LeagueRules::COUNT => LeagueRules::DEFAULT_COUNT,
            LeagueRules::MISSED_WEEK => LeagueRules::DEFAULT_MISSED_WEEK,
            LeagueRules::OVERALL => LeagueRules::DEFAULT_OVERALL,
            LeagueRules::EVERYBODY => LeagueRules::DEFAULT_EVERYBODY,
            default => LeagueRules::DEFAULT_SIDES,
        };
    }

    /**
     * The label of each param the stored rules can name in a warning (`family.param` => translation key) - the chosen
     * strategy's for a single family, every strategy's for a list family (the first that has the name).
     *
     * @return array<string, string>
     */
    public function paramLabelKeys(LeagueRules $rules): array
    {
        $labels = [];

        foreach ([...self::SINGLE, ...self::LISTS] as $family) {
            $strategies = self::isList($family) ? $this->strategies($family) : [$this->registry($family)->get($this->chosenKey($rules, $family))];

            foreach ($strategies as $strategy) {
                foreach ($strategy->paramsSchema() as $param) {
                    $labels[$family . '.' . $param->name] ??= $strategy->translationPrefix() . '.params.' . $param->name;
                }
            }
        }

        // A division's own points that could not be used (moving-divisions.md Part 2, LeagueRulesResolver)
        $labels[LeagueRules::SCORING . '.' . LeagueRules::DIVISION_SCORING] = 'league_manage.rules.division_scoring.label';

        return $labels;
    }
}
