<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Events\PuzzlesAddedToCollection;
use SpeedPuzzling\Web\Services\AwaitedPuzzles;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A puzzle came into a collection of the player's own puzzles: the one they ordered or wished for is here
 * (docs/features/collections/types-and-look.md "Done (To do, Ordered, Wishlist)"). An import takes the event off and calls the
 * service itself (ImportRowAdder, UnlistedPairer).
 */
#[AsMessageHandler]
readonly final class FinishAwaitedWhenAddedToCollection
{
    public function __construct(
        private AwaitedPuzzles $awaitedPuzzles,
    ) {
    }

    public function __invoke(PuzzlesAddedToCollection $event): void
    {
        if ($event->countsAsOwned) {
            $this->awaitedPuzzles->gotten($event->playerId, $event->puzzleIds);
        }
    }
}
