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
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueRules;

/**
 * A league's stored rules as strategy objects for the calculator (J20). Never fails on read, and falls back to a
 * family's default strategy only for a key no strategy takes any more (an unknown tie-break or award is left out) -
 * `unknownFamilies`. Params are read leniently: an unknown param is dropped and an invalid value takes its default,
 * the strategy stays - `droppedParams`. A `v` newer than LeagueRules::VERSION is read as far as understood -
 * `newerVersion`. The calculator turns each into an organiser warning.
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
        $dropped = [];
        $tieBreaks = [];
        $awards = [];

        foreach ($rules->tieBreaks as $choice) {
            $resolved = self::resolveOrNull($this->tieBreaks, $choice, LeagueRules::TIE_BREAKS, $dropped);

            if ($resolved === null) {
                $unknown[LeagueRules::TIE_BREAKS] = true;
            } else {
                $tieBreaks[] = $resolved;
            }
        }

        foreach ($rules->awards as $choice) {
            $resolved = self::resolveOrNull($this->awards, $choice, LeagueRules::AWARDS, $dropped);

            if ($resolved === null) {
                $unknown[LeagueRules::AWARDS] = true;
            } else {
                $awards[] = $resolved;
            }
        }

        // A plain setting with a value this code does not know is read as its default - said like an unknown rule
        foreach ($rules->unreadSettings as $setting) {
            $unknown[$setting] = true;
        }

        return new LeagueResolvedRules(
            scoring: self::resolveOrDefault($this->scoringModes, $rules->scoring, LeagueRules::DEFAULT_SCORING, $unknown, $dropped, LeagueRules::SCORING),
            count: self::resolveOrDefault($this->countPolicies, $rules->count, LeagueRules::DEFAULT_COUNT, $unknown, $dropped, LeagueRules::COUNT),
            missedWeek: self::resolveOrDefault($this->missedWeekRules, $rules->missedWeek, LeagueRules::DEFAULT_MISSED_WEEK, $unknown, $dropped, LeagueRules::MISSED_WEEK),
            tieBreaks: $tieBreaks,
            sides: self::resolveOrDefault($this->sideRules, $rules->sides, LeagueRules::DEFAULT_SIDES, $unknown, $dropped, LeagueRules::SIDES),
            awards: $awards,
            roundRules: $rules->standingRules(),
            unknownFamilies: array_map(strval(...), array_keys($unknown)),
            droppedParams: $dropped,
            newerVersion: $rules->version > LeagueRules::VERSION,
            divisionsFrom: $rules->divisionsFrom,
            divisionTables: $rules->divisionTables,
        );
    }

    /**
     * @template T of LeagueRule
     *
     * @param LeagueRuleRegistry<T> $registry
     * @param array<string, true> $unknown
     * @param list<string> $dropped
     *
     * @return LeagueResolvedRule<T>
     */
    private static function resolveOrDefault(LeagueRuleRegistry $registry, LeagueRuleChoice $choice, string $defaultKey, array &$unknown, array &$dropped, string $family): LeagueResolvedRule
    {
        $resolved = self::resolveOrNull($registry, $choice, $family, $dropped);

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
     * @param list<string> $dropped
     *
     * @return null|LeagueResolvedRule<T> null = no strategy takes the key any more
     */
    private static function resolveOrNull(LeagueRuleRegistry $registry, LeagueRuleChoice $choice, string $family, array &$dropped): null|LeagueResolvedRule
    {
        if ($registry->has($choice->key) === false) {
            return null;
        }

        $rule = $registry->get($choice->key);
        $read = LeagueRuleParam::readAll($rule->paramsSchema(), $choice->params);

        foreach ($read['dropped'] as $param) {
            $dropped[] = $family . '.' . $param;
        }

        try {
            return new LeagueResolvedRule($rule, $rule->validate($read['params']));
        } catch (InvalidLeagueRules) {
            // The params pass one by one but not together (a strategy's own cross-check) - its defaults
            $dropped[] = $family . '.*';

            return new LeagueResolvedRule($rule, $rule->validate([]));
        }
    }
}
