<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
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
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleRegistry;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringModes;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueSideRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreaks;
use SpeedPuzzling\Web\Value\League\LeaguePointsFrom;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRules;

/**
 * Checks league rules against the registered strategies before a handler stores them (CreateLeague, EditLeague - J20):
 * every key must name a strategy of its family, every params object must pass the strategy's validate(). Returns the
 * rules with the params normalised (defaults filled), as they are stored.
 *
 * Points per division (moving-divisions.md Part 2): each division's params pass the chosen mode's validate() - a refusal
 * names `divisionScoring.<division id>.<param>`; with the league's divisions known, a division of another league is
 * refused (`divisionScoring.<id>`); a mode without params stores none. Points by the place in the whole round (Part 7) go
 * with one list for everybody: refused next to `divisionScoring` (`pointsFrom`), not stored for a mode that has no use for it.
 */
readonly final class LeagueRulesValidator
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
     * @param null|list<string> $divisionIds the league's divisions (null = not checked - a league being made has none)
     *
     * @throws InvalidLeagueRules `field` = the family (and param)
     */
    public function validate(LeagueRules $rules, null|array $divisionIds = null): LeagueRules
    {
        if ($rules->version > LeagueRules::VERSION) {
            throw new InvalidLeagueRules('v', sprintf('These rules were written by a newer version (v%d).', $rules->version));
        }

        foreach ($rules->unreadSettings as $setting) {
            throw new InvalidLeagueRules($setting, sprintf('Unknown value of %s.', $setting));
        }

        $scoring = self::checked($this->scoringModes, $rules->scoring, LeagueRules::SCORING);
        $mode = $this->scoringModes->get($scoring->key);
        $known = $divisionIds !== null ? array_flip(array_map(strtolower(...), $divisionIds)) : null;
        $divisionScoring = [];

        foreach ($rules->divisionScoring as $divisionId => $params) {
            $field = LeagueRules::DIVISION_SCORING . '.' . $divisionId;

            if ($known !== null && !isset($known[$divisionId])) {
                throw new InvalidLeagueRules($field, sprintf('The league has no division %s.', $divisionId));
            }

            try {
                $divisionScoring[$divisionId] = $mode->validate($params);
            } catch (InvalidLeagueRules $refused) {
                // `scoring.<param>` of the mode → the division's own field
                $param = str_starts_with($refused->field, LeagueRules::SCORING . '.') ? substr($refused->field, strlen(LeagueRules::SCORING)) : '';

                throw new InvalidLeagueRules($field . $param, $refused->getMessage());
            }
        }

        if ($rules->pointsFrom === LeaguePointsFrom::WholeRound && $divisionScoring !== []) {
            throw new InvalidLeagueRules(LeagueRules::POINTS_FROM, 'Points by the place in the whole round use one list for every division - leave divisionScoring out.');
        }

        return $rules
            ->withChoice(LeagueRules::SCORING, $scoring)
            ->withPointsFrom(LeagueRuleFamilies::scoresByPlace($mode, $scoring->params) ? $rules->pointsFrom : LeaguePointsFrom::Division)
            ->withDivisionScoring($mode->paramsSchema() === [] ? [] : $divisionScoring)
            ->withChoice(LeagueRules::COUNT, self::checked($this->countPolicies, $rules->count, LeagueRules::COUNT))
            ->withChoice(LeagueRules::MISSED_WEEK, self::checked($this->missedWeekRules, $rules->missedWeek, LeagueRules::MISSED_WEEK))
            ->withList(LeagueRules::TIE_BREAKS, array_map(fn (LeagueRuleChoice $choice): LeagueRuleChoice => self::checked($this->tieBreaks, $choice, LeagueRules::TIE_BREAKS), $rules->tieBreaks))
            ->withChoice(LeagueRules::SIDES, self::checked($this->sideRules, $rules->sides, LeagueRules::SIDES))
            ->withList(LeagueRules::AWARDS, array_map(fn (LeagueRuleChoice $choice): LeagueRuleChoice => self::checked($this->awards, $choice, LeagueRules::AWARDS), $rules->awards))
            ->withChoice(LeagueRules::OVERALL, self::checked($this->overallRules, $rules->overall, LeagueRules::OVERALL))
            ->withChoice(LeagueRules::EVERYBODY, self::checked($this->everybodyRules, $rules->everybody, LeagueRules::EVERYBODY));
    }

    /**
     * @template T of \SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule
     *
     * @param LeagueRuleRegistry<T> $registry
     *
     * @throws InvalidLeagueRules
     */
    private static function checked(LeagueRuleRegistry $registry, LeagueRuleChoice $choice, string $family): LeagueRuleChoice
    {
        if ($registry->has($choice->key) === false) {
            throw new InvalidLeagueRules($family, sprintf('No %s rule "%s".', $family, $choice->key));
        }

        return $choice->withParams($registry->get($choice->key)->validate($choice->params));
    }
}
