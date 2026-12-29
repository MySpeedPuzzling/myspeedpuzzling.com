<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAward;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicy;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueEverybodyRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueOverallRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringMode;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueSideRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreak;
use SpeedPuzzling\Web\Value\League\LeagueDivisionsFrom;
use SpeedPuzzling\Web\Value\League\LeagueDivisionTables;
use SpeedPuzzling\Web\Value\League\LeaguePointsFrom;
use SpeedPuzzling\Web\Value\StandingRules;

/**
 * A league's rules resolved to strategy objects (LeagueRulesResolver) - what LeagueCalculator::compute() receives.
 * `unknownFamilies` = the families whose stored key no strategy takes any more: read as the family default
 * (LeagueWarningKind::UnknownRule). `droppedParams` = `family.param` of stored params the strategy does not take or
 * with invalid values: dropped, the default used, the strategy kept (RuleParamDropped). `newerVersion` = the rules'
 * `v` is newer than this code (RulesNewerVersion). `divisionsFrom` / `divisionTables` = the plain settings of divisions
 * (moving-divisions.md Part 1). `divisionScoring` = the scoring mode with each division's own params (Part 2), by league
 * division id - a division not in it scores with the league's. `overall` = the table across the divisions (Part 3, null =
 * none), `pointsFrom` = whose place brings the points (Part 7), `overallCount` = the count rule that table keeps its weeks by (the league's, with the overall's own best N).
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
     * @param array<string, LeagueResolvedRule<LeagueScoringMode>> $divisionScoring league division id => its scoring
     * @param null|LeagueResolvedRule<LeagueOverallRule> $overall
     * @param null|LeagueResolvedRule<LeagueCountPolicy> $overallCount null = the league's
     * @param null|LeagueResolvedRule<LeagueEverybodyRule> $everybody the table of everybody (side-tables.md, LeagueParts)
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
        public array $divisionScoring = [],
        public null|LeagueResolvedRule $overall = null,
        public null|LeagueResolvedRule $overallCount = null,
        public null|LeagueResolvedRule $everybody = null,
        public LeaguePointsFrom $pointsFrom = LeaguePointsFrom::Division,
    ) {
    }

    /**
     * Whether the league asks for a table across its divisions (it is made only with 2 divisions or more).
     */
    public function hasOverall(): bool
    {
        return $this->overall !== null && $this->overall->rule->makesTable($this->overall->params);
    }

    /**
     * The count rule of the overall table (moving-divisions.md Part 3): the league's, with the overall's own best N.
     *
     * @return LeagueResolvedRule<LeagueCountPolicy>
     */
    public function countOfOverall(): LeagueResolvedRule
    {
        return $this->overallCount ?? $this->count;
    }

    /**
     * The same rules as the overall table reads them - its own count rule (for the words and lines that read `count`:
     * LeagueRulesInWords, the public page's chips and "Not ranked yet").
     */
    public function forOverall(): self
    {
        return new self(
            scoring: $this->scoring,
            count: $this->countOfOverall(),
            missedWeek: $this->missedWeek,
            tieBreaks: $this->tieBreaks,
            sides: $this->sides,
            awards: $this->awards,
            roundRules: $this->roundRules,
            unknownFamilies: $this->unknownFamilies,
            droppedParams: $this->droppedParams,
            newerVersion: $this->newerVersion,
            divisionsFrom: $this->divisionsFrom,
            divisionTables: $this->divisionTables,
            divisionScoring: $this->divisionScoring,
            overall: $this->overall,
            overallCount: $this->overallCount,
            everybody: $this->everybody,
            pointsFrom: $this->pointsFrom,
        );
    }

    /**
     * The scoring mode and its params for one division's results (null = a league without divisions). One mode for the
     * whole league, its params per division when the league sets them (moving-divisions.md Part 2), else the league's.
     *
     * @return LeagueResolvedRule<LeagueScoringMode>
     */
    public function scoringFor(null|string $divisionId): LeagueResolvedRule
    {
        return $divisionId !== null ? $this->divisionScoring[strtolower($divisionId)] ?? $this->scoring : $this->scoring;
    }

    /**
     * Whether some division scores with params of its own.
     */
    public function scoresPerDivision(): bool
    {
        return $this->divisionScoring !== [];
    }

    /**
     * Whether the place in the whole round brings the points, not the one in the division (moving-divisions.md Part 7).
     */
    public function scoresWholeRound(): bool
    {
        return $this->pointsFrom === LeaguePointsFrom::WholeRound;
    }

    public function divisionsFromEvent(): bool
    {
        return $this->divisionsFrom === LeagueDivisionsFrom::Event;
    }
}
