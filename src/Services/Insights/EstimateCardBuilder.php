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
 * - the tab: the one asked for (the switch, the chooser), else D3 - the viewer's habit of the last 30 days;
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
    ): EstimateCard {
        if ($solo->showsTimes() === false) {
            return new EstimateCard($puzzleId, $piecesCount, $solo, LineUpKind::Solo, ViewerLineUpChoices::none(), collectionContext: $collectionContext);
        }

        $choices = $viewer->hasLineUps ? $this->viewerLineUps->forViewer($viewer) : ViewerLineUpChoices::none();
        $lineUp = $codes !== [] && $tab !== LineUpKind::Solo ? $this->viewerLineUps->newLineUp($viewer, $codes) : null;
        // A stored "Estimates for" line-up wins over D3's habit (an explicit choice beats an inferred one); D3 applies only
        // while the setting is unset - the column cannot tell "Solo chosen" from "never chosen", so null = not set = D3
        // (docs/features/pair-team-predictions/README.md "As built: steps 4-5"). A stored team that is no longer a
        // choice (blocked, archived) counts as unset.
        $stored = $choices->byTeamId($viewer->estimatesLineUp?->teamId);
        $tab = $lineUp?->kind() ?? $tab ?? $stored?->kind() ?? $choices->defaultTabKind();

        if ($tab !== LineUpKind::Solo && $lineUp === null) {
            $lineUp = self::ofKind($choices->byTeamId($teamId), $tab)
                ?? self::ofKind($choices->byTeamId($viewer->estimatesLineUp?->teamId), $tab)
                ?? $choices->defaultOf($tab);
        }

        $lineUpEstimates = $lineUp !== null ? $this->resolveLineUpEstimates->forViewer($viewer, $lineUp, [$puzzleId]) : null;

        return new EstimateCard($puzzleId, $piecesCount, $solo, $tab, $choices, $lineUp, $lineUpEstimates, $collectionContext);
    }

    private static function ofKind(null|LineUp $lineUp, LineUpKind $kind): null|LineUp
    {
        return $lineUp !== null && $lineUp->kind() === $kind ? $lineUp : null;
    }
}
