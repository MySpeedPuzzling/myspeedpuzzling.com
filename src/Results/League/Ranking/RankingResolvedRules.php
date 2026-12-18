<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRule;
use SpeedPuzzling\Web\Services\Leagues\Ranking\Rules\RankingPeriodRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicy;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringMode;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use SpeedPuzzling\Web\Value\League\Ranking\RankingEventCounts;
use SpeedPuzzling\Web\Value\League\Ranking\RankingTogether;

/**
 * A ranking's stored rules as strategies with their checked params (RankingRuleBook::resolve()).
 */
readonly final class RankingResolvedRules
{
    /**
     * @param LeagueResolvedRule<covariant LeagueRule> $scoring a LeagueScoringMode, or PointsGivenRule
     * @param LeagueResolvedRule<RankingPeriodRule> $period
     * @param LeagueResolvedRule<LeagueCountPolicy> $count
     */
    public function __construct(
        public LeagueResolvedRule $scoring,
        public LeagueResolvedRule $period,
        public LeagueResolvedRule $count,
        public RankingTogether $together,
        public RankingEventCounts $eventCounts = RankingEventCounts::Once,
    ) {
    }

    /**
     * The strategy that makes points of a round's results; null = the organiser gives the points.
     */
    public function scoringMode(): null|LeagueScoringMode
    {
        return $this->scoring->rule instanceof LeagueScoringMode ? $this->scoring->rule : null;
    }

    /**
     * Whether the numbers are percentages - stored in hundredths either way.
     */
    public function inPercent(): bool
    {
        return $this->scoringMode()?->valueFormat($this->scoring->params) === LeagueValueFormat::BasisPoints;
    }

    /**
     * The start of the keys that count something: events, or results when every round counts on its own.
     */
    public function words(): string
    {
        return $this->eventCounts === RankingEventCounts::EveryRound ? 'league_ranking.in_results.' : 'league_ranking.';
    }

    public function firstDay(DateTimeImmutable $today): null|DateTimeImmutable
    {
        return $this->period->rule->firstDay($today, $this->period->params);
    }

    /**
     * The fewest events in the period to be ranked - at least one.
     */
    public function eventsNeeded(): int
    {
        return max(1, $this->count->rule->minWeeksToRank($this->count->params));
    }

    /**
     * How many of `$events` in the period count.
     */
    public function eventsCounting(int $events): int
    {
        return min($events, $this->count->rule->required($events, $events, $this->count->params));
    }

    /**
     * The "best N" of the rules; null = all of them count.
     */
    public function bestN(): null|int
    {
        $n = $this->count->params['n'] ?? null;

        return is_int($n) ? $n : null;
    }
}
