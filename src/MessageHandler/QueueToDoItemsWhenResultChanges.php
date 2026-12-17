<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Events\PuzzleSolved;
use SpeedPuzzling\Web\Events\PuzzleSolvingTimeDeleted;
use SpeedPuzzling\Web\Events\PuzzleSolvingTimeModified;
use SpeedPuzzling\Web\Message\SettleToDoItems;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * These events run in the request that saves the result. A To do list must never slow nor break that
 * (docs/features/collections/types-and-look.md): this does exactly one thing - queue the async message, as
 * QueueFeedEventWhenPuzzleSolved does. No reads, nothing to decide; whatever goes wrong later goes wrong in the worker.
 *
 * A result moved to another puzzle, or with its puzzle in a merge, is a modified one too. An import records no
 * PuzzleSolved: ImportedResultsFollowUp queues the same message for a whole batch.
 */
#[AsMessageHandler]
readonly final class QueueToDoItemsWhenResultChanges
{
    public function __construct(
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(PuzzleSolved|PuzzleSolvingTimeModified|PuzzleSolvingTimeDeleted $event): void
    {
        $this->messageBus->dispatch(new SettleToDoItems([$event->puzzleSolvingTimeId->toString()]));
    }
}
