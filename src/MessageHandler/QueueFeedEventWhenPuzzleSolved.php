<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Events\PuzzleSolved;
use SpeedPuzzling\Web\Message\RecordResultInFeed;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * PuzzleSolved runs in the request that saved the result (sync, for the statistics). The feed must never slow nor break
 * the add form (docs/features/home-feed/phase-2-feed.md "Write path"): this does exactly one thing - queue the async
 * message, one INSERT into messenger_messages inside the same transaction. No reads. Imports and bulk backlogs (not newsworthy,
 * known on the event) queue nothing, so a 3,000-row spreadsheet import never floods `async`.
 */
#[AsMessageHandler]
readonly final class QueueFeedEventWhenPuzzleSolved
{
    public function __construct(
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(PuzzleSolved $event): void
    {
        if ($event->newsworthy === false) {
            return;
        }

        $this->messageBus->dispatch(new RecordResultInFeed($event->puzzleSolvingTimeId->toString()));
    }
}
