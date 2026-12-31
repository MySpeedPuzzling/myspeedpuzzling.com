<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\RemindOfRoundWithoutCard;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PushDeviceRepository;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Services\Push\PushFanOut;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushCategory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The ordinary push PushOnNotificationCreated left to the card, for one iPhone
 */
#[AsMessageHandler]
readonly final class RemindOfRoundWithoutCardHandler
{
    public function __construct(
        private NotificationRepository $notificationRepository,
        private PushDeviceRepository $pushDeviceRepository,
        private GetPushTargets $getPushTargets,
        private GetNotifications $getNotifications,
        private PushComposer $pushComposer,
        private PushFanOut $pushFanOut,
    ) {
    }

    public function __invoke(RemindOfRoundWithoutCard $message): void
    {
        $device = $this->pushDeviceRepository->findByInstallationId($message->installationId);
        $reminder = $this->notificationRepository->findRoundReminder($message->playerId, $message->roundId);

        // The reminder belongs to somebody who is still going, and to their own phone with this kind of push switched on
        if (
            $device === null
            || $reminder?->targetCompetitionParticipant?->isGoing() !== true
            || in_array($device->id->toString(), $this->getPushTargets->devicesFor($message->playerId, PushCategory::RoundSoon), true) === false
        ) {
            return;
        }

        $notificationId = $reminder->id->toString();
        $row = $this->getNotifications->oneForPlayer($message->playerId, $notificationId);
        $push = $row !== null && $row->readAt === null ? $this->pushComposer->forNotification($row, $notificationId, $device->player->locale) : null;

        if ($push !== null) {
            $this->pushFanOut->send($message->playerId, [$device->id->toString()], $push, NotificationType::RoundStartsSoon, $notificationId);
        }
    }
}
