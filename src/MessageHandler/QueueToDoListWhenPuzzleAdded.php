<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use SpeedPuzzling\Web\Events\PuzzleAddedToCollection;
use SpeedPuzzling\Web\Message\SettleToDoList;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Puzzles came onto a To do list: a result the player already has may finish them (docs/features/collections/
 * types-and-look.md "Done (To do, Ordered, Wishlist)"). Only queued, as QueueToDoItemsWhenResultChanges does - and one
 * message per list and flush, so adding 300 selected puzzles queues one, not 300. The events of a flush are handled
 * in DomainEventsSubscriber's postFlush; this listener runs after it (lower priority) and sends what they collected,
 * once the transaction has committed (DispatchAfterCurrentBusStamp).
 */
#[AsMessageHandler]
#[AsDoctrineListener(event: Events::postFlush, priority: -10)]
final class QueueToDoListWhenPuzzleAdded implements ResetInterface
{
    /** @var array<string, array<string, true>> list id => puzzle ids */
    private array $pending = [];

    public function __construct(
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(PuzzleAddedToCollection $event): void
    {
        if ($event->toDoListId !== null) {
            $this->pending[$event->toDoListId][$event->puzzleId] = true;
        }
    }

    public function postFlush(): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as $listId => $puzzleIds) {
            $this->messageBus->dispatch(new SettleToDoList($listId, array_keys($puzzleIds)), [new DispatchAfterCurrentBusStamp()]);
        }
    }

    public function reset(): void
    {
        $this->pending = [];
    }
}
