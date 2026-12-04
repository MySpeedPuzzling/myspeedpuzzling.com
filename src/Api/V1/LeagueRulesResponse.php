<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

/**
 * How a league adds up: one strategy per rule family (open keys - new ones may appear), the round score rules.
 */
final class LeagueRulesResponse
{
    /** @var array<LeagueRuleChoiceResponse> */
    public array $tieBreaks;

    /** @var array<LeagueRuleChoiceResponse> */
    public array $awards;

    /**
     * @param array<LeagueRuleChoiceResponse> $tieBreaks
     * @param array<LeagueRuleChoiceResponse> $awards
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
    ) {
        $this->tieBreaks = $tieBreaks;
        $this->awards = $awards;
    }
}
