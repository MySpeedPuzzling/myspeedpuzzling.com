<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\NotificationCounts;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Services\MercureNotifier;

/**
 * Publishes players' bell counts to their own Mercure topics (docs/features/notifications.md "Live badge"): one COUNT
 * per player (GetNotifications::countUnreadForReader() - exactly what their badge shows, whoever's request this is)
 * unless the count is known. Fail-open: a hub that is down or a failing count is logged and the rest of the batch
 * skipped - the next page view shows the right number anyway.
 */
readonly final class NotificationCountPublisher
{
    public function __construct(
        private GetNotifications $getNotifications,
        private MercureNotifier $mercureNotifier,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, null|int> $players player id => the known count, null = count it
     */
    public function publish(array $players): void
    {
        foreach ($players as $playerId => $knownCount) {
            $playerId = (string) $playerId;

            try {
                $count = $knownCount ?? $this->getNotifications->countUnreadForReader($playerId);
            } catch (\Throwable $exception) {
                $this->logger->warning('Could not count the unread notifications to publish', [
                    'exception' => $exception,
                ]);

                return;
            }

            // The hub is down or not answering (MercureNotifier logged it): the rest would wait for it too
            if ($this->mercureNotifier->notifyNotificationsCountChanged($playerId, $count) === false) {
                return;
            }
        }
    }
}
