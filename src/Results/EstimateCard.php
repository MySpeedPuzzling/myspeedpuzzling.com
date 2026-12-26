<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\LineUp;
use SpeedPuzzling\Web\Value\LineUpKind;

/**
 * The puzzle page's estimate card (EstimateCardBuilder, docs/features/insights/estimates.md +
 * docs/features/pair-team-predictions/README.md D3, D5): the solo estimates as before, and - for a member who sees
 * times - the Solo · Pair · Team switch with the line-up shown on a Pair / Team tab and its estimate.
 */
readonly final class EstimateCard
{
    public function __construct(
        public string $puzzleId,
        public int $piecesCount,
        public PersonalEstimates $solo,
        public LineUpKind $tab,
        public ViewerLineUpChoices $choices,
        // The line-up of the Pair / Team tab (the chosen one, the "Estimates for" one or the default); null on Solo and
        // on a tab without a line-up of its kind
        public null|LineUp $lineUp = null,
        public null|LineUpEstimates $lineUpEstimates = null,
        /** @var null|array{hardest: bool, rank: int<1, 3>} */
        public null|array $collectionContext = null,
        // The viewer is in a pair or team, offered or not
        public bool $viewerHasLineUps = false,
    ) {
    }

    /**
     * The switch shows only to a viewer who gets times (not the free lock, not opted out)
     */
    public function showsTabs(): bool
    {
        return $this->solo->showsTimes();
    }

    public function lineUpEstimate(): null|LineUpEstimate
    {
        return $this->lineUpEstimates?->of($this->puzzleId);
    }

    public function soloEstimate(): null|PersonalEstimate
    {
        return $this->solo->of($this->puzzleId);
    }

    /**
     * What a tab without a line-up says (insights.line_up.empty.*): "No pair yet" only to somebody in no pair. One the viewer
     * archived or with a block between the two is left out of the choices: then the question, which is true in every case and
     * never says why
     */
    public function emptyText(): string
    {
        $leftOut = $this->viewerHasLineUps && ($this->choices->kinds === [] || in_array($this->tab, $this->choices->kinds, true));

        return $leftOut ? 'who' : $this->tab->value;
    }

    /**
     * How many line-ups of the tab's kind the chooser offers besides "Choose people…"
     */
    public function lineUpsOfTab(): int
    {
        return count($this->choices->ofKind($this->tab));
    }
}
