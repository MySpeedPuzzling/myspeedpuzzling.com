<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRule;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRules;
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
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringModes;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueSideRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreaks;
use SpeedPuzzling\Web\Value\League\LeaguePointsFrom;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueRules;

/**
 * A league's stored rules as strategy objects for the calculator (J20). Never fails on read, and falls back to a
 * family's default strategy only for a key no strategy takes any more (an unknown tie-break or award is left out) -
 * `unknownFamilies`. Params are read leniently: an unknown param is dropped and an invalid value takes its default,
 * the strategy stays - `droppedParams`. A `v` newer than LeagueRules::VERSION is read as far as understood -
 * `newerVersion`. The calculator turns each into an organiser warning.
 *
 * Points per division (moving-divisions.md Part 2): each division's params are read like the league's against the chosen
 * mode (an invalid one = `scoring.<param>` dropped); with the league's division ids known, a division that no longer
 * exists is dropped (`scoring.divisionScoring`); a scoring key no strategy takes drops them all.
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
        // A default for a hand-made instance (a test with made-up strategies of other families) - the container injects it
        private LeagueOverallRules $overallRules = new LeagueOverallRules([new NoOverall(), new AllResultsOverall()]),
        private LeagueEverybodyRules $everybodyRules = new LeagueEverybodyRules([new NoEverybody(), new OwnPointsEverybody(), new LeagueScoringEverybody()]),
    ) {
    }

    /**
     * @param null|list<string> $divisionIds the league's divisions (null = not known here: every stored one is kept)
     */
    public function resolve(LeagueRules $rules, null|array $divisionIds = null): LeagueResolvedRules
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

        $scoring = self::resolveOrDefault($this->scoringModes, $rules->scoring, LeagueRules::DEFAULT_SCORING, $unknown, $dropped, LeagueRules::SCORING);
        $pointsFrom = $rules->pointsFrom;

        if ($pointsFrom === LeaguePointsFrom::WholeRound && LeagueRuleFamilies::scoresByPlace($scoring->rule, $scoring->params) === false) {
            $pointsFrom = LeaguePointsFrom::Division;
            $dropped[] = LeagueRules::SCORING . '.' . LeagueRules::POINTS_FROM;
        }

        $divisionScoring = [];
        $known = $divisionIds !== null ? array_flip(array_map(strtolower(...), $divisionIds)) : null;

        foreach ($rules->divisionScoring as $divisionId => $params) {
            // One list for everybody in the whole round - a division's own is never read then
            if ($pointsFrom === LeaguePointsFrom::WholeRound || isset($unknown[LeagueRules::SCORING]) || ($known !== null && !isset($known[$divisionId])) || $scoring->rule->paramsSchema() === []) {
                $dropped[] = LeagueRules::SCORING . '.' . LeagueRules::DIVISION_SCORING;

                continue;
            }

            $resolved = self::resolveOrNull($this->scoringModes, $rules->scoring->withParams($params), LeagueRules::SCORING, $dropped);

            if ($resolved !== null) {
                $divisionScoring[$divisionId] = $resolved;
            }
        }

        $count = self::resolveOrDefault($this->countPolicies, $rules->count, LeagueRules::DEFAULT_COUNT, $unknown, $dropped, LeagueRules::COUNT);
        // The overall table (moving-divisions.md Part 3): its own count rule is resolved once here - the calculator, the
        // public page and the rules in words all read this one
        $overall = self::resolveOrDefault($this->overallRules, $rules->overall, LeagueRules::DEFAULT_OVERALL, $unknown, $dropped, LeagueRules::OVERALL);
        $overallCount = $overall->rule->makesTable($overall->params) ? $overall->rule->count($count, $overall->params) : null;

        $everybody = self::resolveOrDefault($this->everybodyRules, $rules->everybody, LeagueRules::DEFAULT_EVERYBODY, $unknown, $dropped, LeagueRules::EVERYBODY);

        return new LeagueResolvedRules(
            scoring: $scoring,
            count: $count,
            missedWeek: self::resolveOrDefault($this->missedWeekRules, $rules->missedWeek, LeagueRules::DEFAULT_MISSED_WEEK, $unknown, $dropped, LeagueRules::MISSED_WEEK),
            tieBreaks: $tieBreaks,
            sides: self::resolveOrDefault($this->sideRules, $rules->sides, LeagueRules::DEFAULT_SIDES, $unknown, $dropped, LeagueRules::SIDES),
            awards: $awards,
            roundRules: $rules->standingRules(),
            unknownFamilies: array_map(strval(...), array_keys($unknown)),
            droppedParams: array_values(array_unique($dropped)),
            newerVersion: $rules->version > LeagueRules::VERSION,
            divisionsFrom: $rules->divisionsFrom,
            divisionTables: $rules->divisionTables,
            divisionScoring: $divisionScoring,
            overall: $overall,
            overallCount: $overallCount,
            everybody: $everybody,
            pointsFrom: $pointsFrom,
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
