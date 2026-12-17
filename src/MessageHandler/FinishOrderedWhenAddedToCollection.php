<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Events\PuzzleAddedToCollection;
use SpeedPuzzling\Web\Services\OrderedPuzzles;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A puzzle came into a collection of the player's own puzzles: the one they had ordered is here
 * (docs/features/collections/types-and-look.md "Done (To do, Ordered)"). An import takes the event off and calls the
 * service itself (ImportRowAdder, UnlistedPairer).
 */
#[AsMessageHandler]
readonly final class FinishOrderedWhenAddedToCollection
{
    public function __construct(
        private OrderedPuzzles $orderedPuzzles,
    ) {
    }

    public function __invoke(PuzzleAddedToCollection $event): void
    {
        if ($event->countsAsOwned) {
            $this->orderedPuzzles->arrived($event->playerId, $event->puzzleId);
        }
    }
}
