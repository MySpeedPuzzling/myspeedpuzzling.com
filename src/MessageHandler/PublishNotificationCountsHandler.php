<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\PublishNotificationCounts;
use SpeedPuzzling\Web\Services\NotificationCounts\NotificationCountPublisher;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The live bell of a batch of players (docs/features/notifications.md "Live badge") - their counts now, read by each
 * reader's own rules. A hub that is down ends the batch (logged); nothing is retried - the next page view is right.
 */
#[AsMessageHandler]
readonly final class PublishNotificationCountsHandler
{
    public function __construct(
        private NotificationCountPublisher $publisher,
    ) {
    }

    public function __invoke(PublishNotificationCounts $message): void
    {
        $this->publisher->publish(array_fill_keys($message->playerIds, null));
    }
}
