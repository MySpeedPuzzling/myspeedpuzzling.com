<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Insights;

use SpeedPuzzling\Web\Results\EstimateCard;
use SpeedPuzzling\Web\Results\PersonalEstimates;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\ViewerLineUpChoices;
use SpeedPuzzling\Web\Value\LineUp;
use SpeedPuzzling\Web\Value\LineUpKind;

/**
 * The puzzle page's estimate card with its Solo · Pair · Team switch (docs/features/pair-team-predictions/README.md):
 * - the tab: the one asked for (the switch, the chooser), else the kind of the result the viewer came from, else the one
 *   they chose last, else the kind of "Estimates for", else D3 - the viewer's habit of the last 30 days. A remembered
 *   tab or a result's kind without a line-up to show is passed over;
 * - the line-up of a Pair / Team tab: one built in "Choose people…" (codes), else a team id asked for, else the
 *   "Estimates for" setting when it is of the tab's kind, else the default of the kind (D2) - a team id from the request
 *   only ever through the viewer's own line-ups (ViewerLineUpChoices::byTeamId());
 * - statements: none more for a viewer who belongs to no pair/team (the profile row says so) or sees no times; else
 *   one for the line-ups, + one for the line-up's estimate on a Pair / Team tab.
 */
readonly final class EstimateCardBuilder
{
    public function __construct(
        private ViewerLineUps $viewerLineUps,
        private ResolveLineUpEstimates $resolveLineUpEstimates,
    ) {
    }

    /**
     * @param null|array{hardest: bool, rank: int<1, 3>} $collectionContext
     * @param list<string> $codes "Choose people…"'s codes
     */
    public function build(
        PlayerProfile $viewer,
        string $puzzleId,
        int $piecesCount,
        PersonalEstimates $solo,
        null|LineUpKind $tab = null,
        null|string $teamId = null,
        array $codes = [],
        null|array $collectionContext = null,
        null|LineUpKind $resultKind = null,
    ): EstimateCard {
        if ($solo->showsTimes() === false) {
            return new EstimateCard($puzzleId, $piecesCount, $solo, LineUpKind::Solo, ViewerLineUpChoices::none(), collectionContext: $collectionContext);
        }

        $choices = $viewer->hasLineUps ? $this->viewerLineUps->forViewer($viewer) : ViewerLineUpChoices::none();
        $lineUp = $codes !== [] && $tab !== LineUpKind::Solo ? $this->viewerLineUps->newLineUp($viewer, $codes) : null;
        // An explicit choice beats an inferred one (docs/features/pair-team-predictions/README.md "Which tab opens"): the
        // tab chosen on the card, the stored "Estimates for" line-up, and D3's habit only while neither is set. A stored
        // team that is no longer a choice (blocked, archived) counts as unset. Chosen people who have not solved together have
        // no team to look up: the profile row checked them on this very request.
        $stored = $viewer->estimatesLineUp?->isNew() === true ? $viewer->estimatesLineUp : $choices->byTeamId($viewer->estimatesLineUp?->teamId);
        $tab = $lineUp?->kind()
            ?? $tab
            ?? self::withSomethingToShow($resultKind, $choices)
            ?? self::withSomethingToShow($viewer->estimateCardTab, $choices)
            ?? $stored?->kind()
            ?? $choices->defaultTabKind();

        if ($tab !== LineUpKind::Solo && $lineUp === null) {
            $lineUp = self::ofKind($choices->byTeamId($teamId) ?? $choices->archivedByTeamId($teamId), $tab)
                ?? self::ofKind($stored, $tab)
                ?? $choices->defaultOf($tab);
        }

        $lineUpEstimates = $lineUp !== null ? $this->resolveLineUpEstimates->forViewer($viewer, $lineUp, [$puzzleId]) : null;

        return new EstimateCard($puzzleId, $piecesCount, $solo, $tab, $choices, $lineUp, $lineUpEstimates, $collectionContext, $viewer->hasLineUps);
    }

    private static function withSomethingToShow(null|LineUpKind $kind, ViewerLineUpChoices $choices): null|LineUpKind
    {
        return $kind === null || $kind === LineUpKind::Solo || $choices->defaultOf($kind) !== null ? $kind : null;
    }

    private static function ofKind(null|LineUp $lineUp, LineUpKind $kind): null|LineUp
    {
        return $lineUp !== null && $lineUp->kind() === $kind ? $lineUp : null;
    }
}
