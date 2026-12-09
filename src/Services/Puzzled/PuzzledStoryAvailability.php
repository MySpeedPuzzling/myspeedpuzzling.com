<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use SpeedPuzzling\Web\Controller\Puzzled\PuzzledStoryController;
use SpeedPuzzling\Web\Query\HasYearInPuzzles;
use SpeedPuzzling\Web\Results\PlayerProfile;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Whether the viewer gets their own Puzzled 2026 story (docs/features/puzzled-2026.md "Who gets a story"): the gate
 * (PuzzledFeature::isVisibleTo() - asked first, so while dark nobody but an admin costs a query) AND a year with at
 * least one solve (HasYearInPuzzles). A year without a solve has no story at all (Jan 2026-12-09): no menu row, no
 * entry card, no announcement, and the story URL sends them to the Hub. The menu row asks on every page - the answer
 * is kept per request and player (FrankenPHP worker: reset between requests).
 */
final class PuzzledStoryAvailability implements ResetInterface
{
    /** @var array<string, bool> */
    private array $hasYear = [];

    public function __construct(
        readonly private PuzzledFeature $puzzledFeature,
        readonly private HasYearInPuzzles $hasYearInPuzzles,
    ) {
    }

    public function isStoryFor(null|PlayerProfile $viewer): bool
    {
        if ($viewer === null || $this->puzzledFeature->isVisibleTo($viewer) === false) {
            return false;
        }

        return $this->hasYear($viewer);
    }

    /**
     * Only the year, the gate left aside - for a caller that has asked the gate itself (the story's controller: a 404
     * before anything else)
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
