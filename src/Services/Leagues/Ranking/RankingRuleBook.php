<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRule;
use SpeedPuzzling\Web\Results\League\Ranking\RankingResolvedRules;
use SpeedPuzzling\Web\Services\Leagues\Ranking\Rules\PointsGivenRule;
use SpeedPuzzling\Web\Services\Leagues\Ranking\Rules\RankingPeriods;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicies;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRuleRegistry;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringModes;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\Ranking\RankingRules;

/**
 * Which rules a ranking over time offers, and its stored rules checked and read (docs/features/leagues/ranking.md) - the
 * one place that decides it:
 *
 * - scoring = every league strategy that compares people within their round (points, percentages) and "We give the
 *   points"; times of different puzzles add up to nothing, so the time modes stay with the seasons;
 * - period = RankingPeriods; count = the leagues' count policies. The same points = the same place: no tie-breaks.
 *
 * resolve() never fails on read: an unknown key or param takes its default, as LeagueRulesResolver does.
 */
readonly final class RankingRuleBook
{
    private PointsGivenRule $pointsGiven;

    public function __construct(
        private LeagueScoringModes $scoringModes,
        private LeagueCountPolicies $countPolicies,
        private RankingPeriods $periods,
    ) {
        $this->pointsGiven = new PointsGivenRule();
    }

    /**
     * @return array<string, LeagueRule> key => strategy
     */
    public function scorings(): array
    {
        $scorings = [];

        foreach ($this->scoringModes->all() as $mode) {
            if ($mode->comparesInField($mode->validate([]))) {
                $scorings[$mode->key()] = $mode;
            }
        }

        $scorings[PointsGivenRule::KEY] = $this->pointsGiven;

        return $scorings;
    }

    /**
     * @return array<string, LeagueRule>
     */
    public function periods(): array
    {
        return self::byKey($this->periods);
    }

    /**
     * The rules with every param checked and filled in, as they are stored.
     *
     * @throws InvalidLeagueRules
     */
    public function validate(RankingRules $rules): RankingRules
    {
        if ($rules->version > RankingRules::VERSION) {
            throw new InvalidLeagueRules('v', sprintf('These rules were written by a newer version (v%d).', $rules->version));
        }

        return new RankingRules(
            scoring: self::checked($this->scorings(), $rules->scoring, RankingRules::SCORING),
            period: self::checked($this->periods(), $rules->period, RankingRules::PERIOD),
            count: self::checked(self::byKey($this->countPolicies), $rules->count, RankingRules::COUNT),
            together: $rules->together,
            version: $rules->version,
            eventCounts: $rules->eventCounts,
        );
    }

    public function resolve(RankingRules $rules): RankingResolvedRules
    {
        $scorings = $this->scorings();
        $scoring = $scorings[$rules->scoring->key] ?? null;

        $period = $this->periods->get($this->periods->has($rules->period->key) ? $rules->period->key : RankingRules::DEFAULT_PERIOD);
        $count = $this->countPolicies->get($this->countPolicies->has($rules->count->key) ? $rules->count->key : RankingRules::DEFAULT_COUNT);

        return new RankingResolvedRules(
            scoring: $scoring !== null
                ? new LeagueResolvedRule($scoring, self::params($scoring, $rules->scoring->params))
                : new LeagueResolvedRule($scorings[RankingRules::DEFAULT_SCORING], $scorings[RankingRules::DEFAULT_SCORING]->validate([])),
            period: new LeagueResolvedRule($period, self::params($period, $rules->period->params)),
            count: new LeagueResolvedRule($count, self::params($count, $rules->count->params)),
            together: $rules->together,
            eventCounts: $rules->eventCounts,
        );
    }

    /**
     * @param array<string, LeagueRule> $offered
     *
     * @throws InvalidLeagueRules
     */
    private static function checked(array $offered, LeagueRuleChoice $choice, string $family): LeagueRuleChoice
    {
        $rule = $offered[$choice->key] ?? throw new InvalidLeagueRules($family, sprintf('A ranking has no %s rule "%s".', $family, $choice->key));

        return $choice->withParams($rule->validate($choice->params));
    }

    /**
     * @param array<string, mixed> $params as stored
     *
     * @return array<string, mixed>
     */
    private static function params(LeagueRule $rule, array $params): array
    {
        try {
            return $rule->validate(LeagueRuleParam::readAll($rule->paramsSchema(), $params)['params']);
        } catch (InvalidLeagueRules) {
            return $rule->validate([]);
        }
    }

    /**
     * @param LeagueRuleRegistry<covariant LeagueRule> $registry
     *
     * @return array<string, LeagueRule>
     */
    private static function byKey(LeagueRuleRegistry $registry): array
    {
        $rules = [];

        foreach ($registry->all() as $rule) {
            $rules[$rule->key()] = $rule;
        }

        return $rules;
    }
}
