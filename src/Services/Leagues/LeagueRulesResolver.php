<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRule;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAwards;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicies;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleRegistry;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringModes;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueSideRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreaks;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRules;

/**
 * A league's stored rules as strategy objects for the calculator (J20). Never fails on read: a key no strategy takes
 * any more (or params it refuses) becomes the family default - an unknown tie-break or award is left out - and the
 * family is listed in `unknownFamilies` for the organiser's warning.
 */
readonly final class LeagueRulesResolver
{
    public function __construct(
        private LeagueScoringModes $scoringModes,
        private LeagueCountPolicies $countPolicies,
        private LeagueMissedWeekRules $missedWeekRules,
        private LeagueTieBreaks $tieBreaks,
        private LeagueSideRules $sideRules,
        private LeagueAwards $awards,
    ) {
    }

    public function resolve(LeagueRules $rules): LeagueResolvedRules
    {
        $unknown = [];
        $tieBreaks = [];
        $awards = [];

        foreach ($rules->tieBreaks as $choice) {
            $resolved = self::resolveOrNull($this->tieBreaks, $choice);

            if ($resolved === null) {
                $unknown[LeagueRules::TIE_BREAKS] = true;
            } else {
                $tieBreaks[] = $resolved;
            }
        }

        foreach ($rules->awards as $choice) {
            $resolved = self::resolveOrNull($this->awards, $choice);

            if ($resolved === null) {
                $unknown[LeagueRules::AWARDS] = true;
            } else {
                $awards[] = $resolved;
            }
        }

        return new LeagueResolvedRules(
            scoring: self::resolveOrDefault($this->scoringModes, $rules->scoring, LeagueRules::DEFAULT_SCORING, $unknown, LeagueRules::SCORING),
            count: self::resolveOrDefault($this->countPolicies, $rules->count, LeagueRules::DEFAULT_COUNT, $unknown, LeagueRules::COUNT),
            missedWeek: self::resolveOrDefault($this->missedWeekRules, $rules->missedWeek, LeagueRules::DEFAULT_MISSED_WEEK, $unknown, LeagueRules::MISSED_WEEK),
            tieBreaks: $tieBreaks,
            sides: self::resolveOrDefault($this->sideRules, $rules->sides, LeagueRules::DEFAULT_SIDES, $unknown, LeagueRules::SIDES),
            awards: $awards,
            roundRules: $rules->standingRules(),
            unknownFamilies: array_map(strval(...), array_keys($unknown)),
        );
    }

    /**
     * @template T of LeagueRule
     *
     * @param LeagueRuleRegistry<T> $registry
     * @param array<string, true> $unknown
     *
     * @return LeagueResolvedRule<T>
     */
    private static function resolveOrDefault(LeagueRuleRegistry $registry, LeagueRuleChoice $choice, string $defaultKey, array &$unknown, string $family): LeagueResolvedRule
    {
        $resolved = self::resolveOrNull($registry, $choice);

        if ($resolved !== null) {
            return $resolved;
        }

        $unknown[$family] = true;
        $default = $registry->get($defaultKey);

        return new LeagueResolvedRule($default, $default->validate([]));
    }

    /**
     * @template T of LeagueRule
     *
     * @param LeagueRuleRegistry<T> $registry
     *
     * @return null|LeagueResolvedRule<T> null = no strategy takes the key or its params any more
     */
    private static function resolveOrNull(LeagueRuleRegistry $registry, LeagueRuleChoice $choice): null|LeagueResolvedRule
    {
        if ($registry->has($choice->key) === false) {
            return null;
        }

        $rule = $registry->get($choice->key);

        try {
            return new LeagueResolvedRule($rule, $rule->validate($choice->params));
        } catch (InvalidLeagueRules) {
            return null;
        }
    }
}
