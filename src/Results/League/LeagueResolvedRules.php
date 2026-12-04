<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAward;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicy;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringMode;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueSideRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreak;
use SpeedPuzzling\Web\Value\StandingRules;

/**
 * A league's rules resolved to strategy objects (LeagueRulesResolver) - what LeagueCalculator::compute() receives.
 * `unknownFamilies` = the families whose stored key or params no strategy takes any more: read as the family default,
 * the organiser page warns (LeagueWarningKind::UnknownRule).
 */
readonly final class LeagueResolvedRules
{
    /**
     * @param LeagueResolvedRule<LeagueScoringMode> $scoring
     * @param LeagueResolvedRule<LeagueCountPolicy> $count
     * @param LeagueResolvedRule<LeagueMissedWeekRule> $missedWeek
     * @param list<LeagueResolvedRule<LeagueTieBreak>> $tieBreaks in order
     * @param LeagueResolvedRule<LeagueSideRule> $sides
     * @param list<LeagueResolvedRule<LeagueAward>> $awards
     * @param list<string> $unknownFamilies
     */
    public function __construct(
        public LeagueResolvedRule $scoring,
        public LeagueResolvedRule $count,
        public LeagueResolvedRule $missedWeek,
        public array $tieBreaks,
        public LeagueResolvedRule $sides,
        public array $awards,
        public StandingRules $roundRules,
        public array $unknownFamilies = [],
    ) {
    }
}
