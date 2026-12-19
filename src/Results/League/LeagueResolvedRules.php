<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAward;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicy;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringMode;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueSideRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreak;
use SpeedPuzzling\Web\Value\League\LeagueDivisionsFrom;
use SpeedPuzzling\Web\Value\League\LeagueDivisionTables;
use SpeedPuzzling\Web\Value\StandingRules;

/**
 * A league's rules resolved to strategy objects (LeagueRulesResolver) - what LeagueCalculator::compute() receives.
 * `unknownFamilies` = the families whose stored key no strategy takes any more: read as the family default
 * (LeagueWarningKind::UnknownRule). `droppedParams` = `family.param` of stored params the strategy does not take or
 * with invalid values: dropped, the default used, the strategy kept (RuleParamDropped). `newerVersion` = the rules'
 * `v` is newer than this code (RulesNewerVersion). `divisionsFrom` / `divisionTables` = the plain settings of divisions
 * (moving-divisions.md Part 1).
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
     * @param list<string> $droppedParams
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
        public array $droppedParams = [],
        public bool $newerVersion = false,
        public LeagueDivisionsFrom $divisionsFrom = LeagueDivisionsFrom::Team,
        public LeagueDivisionTables $divisionTables = LeagueDivisionTables::PlayedHere,
    ) {
    }

    /**
     * The scoring mode and its params for one division's results (null = a league without divisions). One mode for the
     * whole league; the params per division arrive with points per division (moving-divisions.md Part 2) - today every
     * division scores with the league's.
     *
     * @return LeagueResolvedRule<LeagueScoringMode>
     */
    public function scoringFor(null|string $divisionId): LeagueResolvedRule
    {
        return $this->scoring;
    }

    public function divisionsFromEvent(): bool
    {
        return $this->divisionsFrom === LeagueDivisionsFrom::Event;
    }
}
