<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Insights;

/**
 * The pairs & teams frame of the Insights page (section 13): what follows the page's filters (PairsTeamsSynergy - the
 * counts, together vs. alone, best results together) and, for members, "How you do together" - each pair's/team's
 * synergy from the pair/team model's stored state (LineUpSynergies, all results together, the filters do not apply).
 */
readonly final class InsightsPairsFrame
{
    public function __construct(
        public PairsTeamsSynergyResult $synergy,
        public LineUpSynergyList $together,
    ) {
    }

    public function resultsCount(): int
    {
        return $this->synergy->pairResultsCount + $this->synergy->teamResultsCount;
    }

    /**
     * The filtered pair/team of a line-up (its "together vs. alone"), null when it has no result in the filters
     */
    public function filtered(string $teamId): null|GroupSynergy
    {
        foreach ([...$this->synergy->pairs, ...$this->synergy->teams] as $group) {
            if ($group->teamId === $teamId) {
                return $group;
            }
        }

        return null;
    }
}
