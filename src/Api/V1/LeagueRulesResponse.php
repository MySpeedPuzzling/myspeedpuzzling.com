<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use Symfony\Component\Serializer\Attribute\Context;

/**
 * How a league adds up: one strategy per rule family (open keys - new ones may appear), the round score rules, and -
 * only when the league sets them - each division's own scoring params (`division_scoring`; a division not listed scores
 * with `scoring.params`), and the overall table's rule (`overall`, left out when none).
 */
final class LeagueRulesResponse
{
    /** @var array<LeagueRuleChoiceResponse> */
    public array $tieBreaks;

    /** @var array<LeagueRuleChoiceResponse> */
    public array $awards;

    /** @var null|array<LeagueDivisionScoringResponse> */
    #[Context(normalizationContext: ['skip_null_values' => true])]
    public null|array $divisionScoring;

    // The table across the divisions (moving-divisions.md Part 3) - left out when the league has none
    #[Context(normalizationContext: ['skip_null_values' => true])]
    public null|LeagueRuleChoiceResponse $overall;

    /**
     * @param array<LeagueRuleChoiceResponse> $tieBreaks
     * @param array<LeagueRuleChoiceResponse> $awards
     * @param null|array<LeagueDivisionScoringResponse> $divisionScoring null = every division scores with the league's
     */
    public function __construct(
        public LeagueRuleChoiceResponse $scoring,
        public LeagueRuleChoiceResponse $count,
        public LeagueRuleChoiceResponse $missedWeek,
        array $tieBreaks,
        public LeagueRuleChoiceResponse $sides,
        array $awards,
        public int $penaltySecondsPerPiece,
        public bool $penaliseFinishedMissing,
        public string $order,
        null|array $divisionScoring = null,
        null|LeagueRuleChoiceResponse $overall = null,
        // Each side ranked on its own (`own`) and the table of everybody (side-tables.md) - left out when not set
        #[Context(normalizationContext: ['skip_null_values' => true])]
        public null|string $sideTables = null,
        #[Context(normalizationContext: ['skip_null_values' => true])]
        public null|LeagueRuleChoiceResponse $everybody = null,
        // `whole_round`: the place in the whole round brings the points, not the one in the division - left out when not set
        #[Context(normalizationContext: ['skip_null_values' => true])]
        public null|string $pointsFrom = null,
    ) {
        $this->tieBreaks = $tieBreaks;
        $this->awards = $awards;
        $this->divisionScoring = $divisionScoring;
        $this->overall = $overall;
    }
}
