<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\DeliverPush;
use SpeedPuzzling\Web\Message\RemovePushDevice;
use SpeedPuzzling\Web\Repository\PushDeviceRepository;
use SpeedPuzzling\Web\Services\Push\ApnsClient;
use SpeedPuzzling\Web\Services\Push\FcmClient;
use SpeedPuzzling\Web\Services\Push\IconNumber;
use SpeedPuzzling\Web\Services\Push\PushDeliveryResult;
use SpeedPuzzling\Web\Value\DayHours;
use SpeedPuzzling\Web\Value\PushPlatform;
use SpeedPuzzling\Web\Value\QuietNotice;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * One push to one device (docs/features/mobile-apps/push-notifications.md "How it flows"). Outside a transaction - it
 * waits for APNs / FCM; a dead token is removed by a message of its own. A busy provider is retried by the transport
 * (30 s, 2 m, 8 m, 30 m), but a push that would arrive more than an hour late is dropped: the bell has it.
 */
#[AsMessageHandler]
readonly final class DeliverPushHandler
{
    public function __construct(
        private PushDeviceRepository $pushDeviceRepository,
        private ApnsClient $apnsClient,
        private FcmClient $fcmClient,
        private IconNumber $iconNumber,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(DeliverPush $message): void
    {
        $device = $this->pushDeviceRepository->find($message->deviceId);

        // Signed out or uninstalled since
        if ($device === null) {
            return;
        }

        $expiresAt = $message->createdAt->modify('+' . $message->message->category->maxAgeSeconds() . ' seconds');

        // A quiet notice rings nobody at night: not a phone that is switched on then either
        if (QuietNotice::tryFrom($message->message->category->value) !== null) {
            $expiresAt = min($expiresAt, DayHours::endOf($message->createdAt, TimezoneIdentifier::daysOf($device->player->timezone, $device->player->country)));
        }

        if ($expiresAt <= $this->clock->now()) {
            $this->logger->info('Push dropped: too late', ['device' => $message->deviceId, 'category' => $message->message->category->value]);

            return;
        }

        $token = $device->token;

        $result = match ($device->platform) {
            PushPlatform::Ios => $this->apnsClient->send($token, $device->environment, $message->message, $expiresAt, $message->deviceId, $this->iconNumber->for($device)),
            PushPlatform::Android => $this->fcmClient->send($token, $message->message, $expiresAt, $message->deviceId),
        };

        match ($result) {
            PushDeliveryResult::Delivered, PushDeliveryResult::Refused, PushDeliveryResult::NotConfigured => null,
            PushDeliveryResult::DeadToken => $this->messageBus->dispatch(new RemovePushDevice($message->deviceId, $token)),
            PushDeliveryResult::Transient => throw new RecoverableMessageHandlingException('The push provider is busy - tried again later'),
        };
    }
}
