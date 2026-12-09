<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Events\PuzzleSolvingTimeModified;
use SpeedPuzzling\Web\Message\RefreshResultInFeed;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * An edited result: its feed row is worked out again - asynchronously, like QueueFeedEventWhenPuzzleSolved: only the queueing
 * happens in the edit's request
 */
#[AsMessageHandler]
readonly final class QueueFeedRefreshWhenSolvingTimeModified
{
    public function __construct(
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(PuzzleSolvingTimeModified $event): void
    {
        $this->messageBus->dispatch(new RefreshResultInFeed($event->puzzleSolvingTimeId->toString()));
    }
}
