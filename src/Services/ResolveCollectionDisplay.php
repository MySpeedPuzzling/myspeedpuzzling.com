<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetCollectionDisplayMode;
use SpeedPuzzling\Web\Query\GetPlayerPuzzleTimes;
use SpeedPuzzling\Web\Results\CollectionDisplay;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\CollectionDisplayMode;

/**
 * Shared by the system and custom collection detail pages: reads the viewer's
 * persisted display mode and loads the viewer's own times only while it shows
 * them. Guests get Off without touching the database, so nothing here runs for
 * them. The personal time estimates on the rows are not part of it
 * (ResolvePersonalEstimates, docs/features/insights/estimates.md).
 */
readonly final class ResolveCollectionDisplay
{
    public function __construct(
        private GetCollectionDisplayMode $getCollectionDisplayMode,
        private GetPlayerPuzzleTimes $getPlayerPuzzleTimes,
    ) {
    }

    /**
     * @param array<string> $puzzleIds the puzzles listed on the page (duplicates are fine)
     * @param null|CollectionDisplayMode $mode Already known - else the viewer's own choice is read
     */
    public function forViewer(null|PlayerProfile $viewer, array $puzzleIds, null|CollectionDisplayMode $mode = null): CollectionDisplay
    {
        if ($viewer === null) {
            return CollectionDisplay::off();
        }

        $mode ??= $this->getCollectionDisplayMode->forPlayer($viewer->playerId);

        if ($mode->showsTimes() === false || $puzzleIds === []) {
            return new CollectionDisplay($mode);
        }

        return new CollectionDisplay(
            mode: $mode,
            myTimes: $this->getPlayerPuzzleTimes->forPuzzles($viewer->playerId, array_values(array_unique($puzzleIds))),
        );
    }
}
