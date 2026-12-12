<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Insights;

use SpeedPuzzling\Web\Value\SynergyVerdict;

/**
 * One pair/team of the viewer in Insights "How you do together" (LineUpSynergies,
 * docs/features/pair-team-predictions/README.md "As built (step 6)"): what the members' own paces predict (the rule
 * part c × D ÷ R on an average puzzle of the piece count they solve most) and the pair/team model's synergy - how much
 * faster or slower they are together than that. `teamName` and `partners` have the shape the frame's group name
 * partial reads (insights/frames/_group_name.html.twig).
 */
readonly final class LineUpSynergy
{
    /**
     * @param list<GroupResultMember> $partners everybody but the viewer, in the team's order (a private one hidden)
     */
    public function __construct(
        public string $teamId,
        public null|string $teamName,
        public int $size,
        public array $partners,
        /** Every result together that is not waiting for verification */
        public int $resultsTogether,
        /** The results the model compared (boxed, timed, a member with a pace) as of its last daily fit */
        public int $resultsCompared,
        public SynergyVerdict $verdict,
        /** e^s − 1: −0.06 = 6 % faster together than the paces predict; null = not shown (too few results, a guest) */
        public null|float $effect,
        /** The pair's/team's own results weigh less than the members' offsets in their other pairs/teams (faded weight < κ) */
        public bool $earlyRead,
        /** c × D ÷ R in seconds: a first try of an average puzzle of $piecesCount pieces; null with a guest or a member without a pace */
        public null|int $ruleSeconds,
        public int $piecesCount,
    ) {
    }

    public function isFaster(): bool
    {
        return $this->verdict === SynergyVerdict::GreatMatch;
    }
}
