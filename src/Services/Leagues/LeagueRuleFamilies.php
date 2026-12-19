<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAwards;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicies;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleRegistry;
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
     * The families with one chosen strategy, in the form's order.
     */
    public const array SINGLE = [LeagueRules::SCORING, LeagueRules::COUNT, LeagueRules::MISSED_WEEK, LeagueRules::SIDES];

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
            default => $rules->sides->key,
        };

        if ($this->registry($family)->has($key)) {
            return $key;
        }

        return match ($family) {
            LeagueRules::SCORING => LeagueRules::DEFAULT_SCORING,
            LeagueRules::COUNT => LeagueRules::DEFAULT_COUNT,
            LeagueRules::MISSED_WEEK => LeagueRules::DEFAULT_MISSED_WEEK,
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
