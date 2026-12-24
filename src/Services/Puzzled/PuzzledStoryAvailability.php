<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use SpeedPuzzling\Web\Controller\Puzzled\PuzzledStoryController;
use SpeedPuzzling\Web\Query\HasYearInPuzzles;
use SpeedPuzzling\Web\Query\IsHintDismissed;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\HintType;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Whether the viewer gets their own Puzzled 2026 story (docs/features/puzzled-2026.md "Who gets a story"): the gate
 * (PuzzledFeature::isVisibleTo()) - every signed-in player. A year without a solve yet gets the community tier (the
 * community's year and an invitation to add a puzzle - Jan 2026-12-19, for the App Store's in-app event; until then
 * such a year had no story at all). `hasYear()` = a year with at least one solve (HasYearInPuzzles): the entry card's
 * words, the public page and its switch (a year without a solve has nothing to show anybody else). The answer is kept
 * per request and player (FrankenPHP worker: reset between requests).
 */
final class PuzzledStoryAvailability implements ResetInterface
{
    /** @var array<string, bool> */
    private array $hasYear = [];

    public function __construct(
        readonly private PuzzledFeature $puzzledFeature,
        readonly private HasYearInPuzzles $hasYearInPuzzles,
        readonly private IsHintDismissed $isHintDismissed,
    ) {
    }

    public function isStoryFor(null|PlayerProfile $viewer): bool
    {
        return $viewer !== null && $this->puzzledFeature->isVisibleTo($viewer);
    }

    /**
     * The account menu's row: the story is theirs and the site still leads there
     */
    public function isMenuRowShownTo(null|PlayerProfile $viewer): bool
    {
        return $this->isStoryFor($viewer) && $this->puzzledFeature->areEntriesInSeason($viewer);
    }

    /**
     * The entry card: in season like the menu row, and they have not hidden it
     */
    public function isEntryShownTo(null|PlayerProfile $viewer): bool
    {
        return $viewer !== null
            && $this->isMenuRowShownTo($viewer)
            && ($this->isHintDismissed)($viewer->playerId, HintType::Puzzled2026Entry) === false;
    }

    /**
     * A year with at least one solve, the gate left aside - for a caller that has asked the gate itself
     */
    public function hasYear(PlayerProfile $player): bool
    {
        return $this->hasYear[$player->playerId] ??= ($this->hasYearInPuzzles)($player->playerId, PuzzledStoryController::YEAR);
    }

    public function reset(): void
    {
        $this->hasYear = [];
    }
}
