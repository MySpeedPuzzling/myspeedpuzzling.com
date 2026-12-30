<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Message\RemindOfRunningStopwatches;
use SpeedPuzzling\Web\Query\GetForgottenStopwatches;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Once per stopwatch (docs/features/stopwatch.md "Still running"). A line nobody opened stops being new once its stopwatch
 * is stopped.
 */
#[AsMessageHandler]
readonly final class RemindOfRunningStopwatchesHandler
{
    public function __construct(
        private GetForgottenStopwatches $getForgottenStopwatches,
        private StopwatchRepository $stopwatchRepository,
        private NotificationRepository $notificationRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return int how many reminders were written
     */
    public function __invoke(RemindOfRunningStopwatches $message): int
    {
        $now = $this->clock->now();

        foreach ($this->notificationRepository->unreadOfStoppedStopwatches() as $notification) {
            $notification->readBy($now);
        }

        $ids = $this->getForgottenStopwatches->toRemindOf($now);

        foreach ($ids as $id) {
            $stopwatch = $this->stopwatchRepository->get($id);

            $this->notificationRepository->save(new Notification(
                id: Uuid::uuid7(),
                player: $stopwatch->player,
                type: NotificationType::StopwatchStillRunning,
                notifiedAt: $now,
                targetStopwatch: $stopwatch,
            ));
        }

        return count($ids);
    }
}
