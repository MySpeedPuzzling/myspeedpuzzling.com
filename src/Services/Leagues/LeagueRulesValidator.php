<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAwards;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicies;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleRegistry;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringModes;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueSideRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreaks;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRules;

/**
 * Checks league rules against the registered strategies before a handler stores them (CreateLeague, EditLeague - J20):
 * every key must name a strategy of its family, every params object must pass the strategy's validate(). Returns the
 * rules with the params normalised (defaults filled), as they are stored.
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
    ) {
    }

    /**
     * @throws InvalidLeagueRules `field` = the family (and param)
     */
    public function validate(LeagueRules $rules): LeagueRules
    {
        if ($rules->version > LeagueRules::VERSION) {
            throw new InvalidLeagueRules('v', sprintf('These rules were written by a newer version (v%d).', $rules->version));
        }

        foreach ($rules->unreadSettings as $setting) {
            throw new InvalidLeagueRules($setting, sprintf('Unknown value of %s.', $setting));
        }

        return $rules
            ->withChoice(LeagueRules::SCORING, self::checked($this->scoringModes, $rules->scoring, LeagueRules::SCORING))
            ->withChoice(LeagueRules::COUNT, self::checked($this->countPolicies, $rules->count, LeagueRules::COUNT))
            ->withChoice(LeagueRules::MISSED_WEEK, self::checked($this->missedWeekRules, $rules->missedWeek, LeagueRules::MISSED_WEEK))
            ->withList(LeagueRules::TIE_BREAKS, array_map(fn (LeagueRuleChoice $choice): LeagueRuleChoice => self::checked($this->tieBreaks, $choice, LeagueRules::TIE_BREAKS), $rules->tieBreaks))
            ->withChoice(LeagueRules::SIDES, self::checked($this->sideRules, $rules->sides, LeagueRules::SIDES))
            ->withList(LeagueRules::AWARDS, array_map(fn (LeagueRuleChoice $choice): LeagueRuleChoice => self::checked($this->awards, $choice, LeagueRules::AWARDS), $rules->awards));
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
