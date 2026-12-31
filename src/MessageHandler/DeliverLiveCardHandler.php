<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\DeliverLiveCard;
use SpeedPuzzling\Web\Message\RemoveLiveCardToken;
use SpeedPuzzling\Web\Message\RemovePushDevice;
use SpeedPuzzling\Web\Repository\LiveCardTokenRepository;
use SpeedPuzzling\Web\Repository\PushDeviceRepository;
use SpeedPuzzling\Web\Services\LiveCard\LiveCardPushSwitch;
use SpeedPuzzling\Web\Services\LiveCard\StopwatchCards;
use SpeedPuzzling\Web\Services\Push\ApnsClient;
use SpeedPuzzling\Web\Services\Push\FcmClient;
use SpeedPuzzling\Web\Services\Push\PushDeliveryResult;
use SpeedPuzzling\Web\Value\LiveCardEvent;
use SpeedPuzzling\Web\Value\PushPlatform;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * One change of a card to one phone, in the words of the player signed in on it. Outside a transaction - it waits for APNs / FCM.
 * A busy provider is retried by the transport (30 s, 2 m, 8 m, 30 m); each try looks at the stopwatch again.
 */
#[AsMessageHandler]
readonly final class DeliverLiveCardHandler
{
    // Apple ends a card after 8 hours by itself; a phone that was offline takes the newest change within that
    private const string EXPIRES_IN = '+8 hours';

    public function __construct(
        private LiveCardTokenRepository $liveCardTokenRepository,
        private PushDeviceRepository $pushDeviceRepository,
        private StopwatchCards $stopwatchCards,
        private LiveCardPushSwitch $switch,
        private ApnsClient $apnsClient,
        private FcmClient $fcmClient,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(DeliverLiveCard $message): void
    {
        $expiresAt = $message->createdAt->modify(self::EXPIRES_IN);

        if ($this->switch->isOn === false || $expiresAt <= $this->clock->now()) {
            return;
        }

        $cardToken = $message->platform === PushPlatform::Ios ? $this->liveCardTokenRepository->find($message->targetId) : null;
        $device = $message->platform === PushPlatform::Android ? $this->pushDeviceRepository->find($message->targetId) : null;
        $player = $cardToken->player ?? $device?->player;

        // Signed out, uninstalled or over since
        if ($player === null) {
            return;
        }

        $push = $this->stopwatchCards->push($message->stopwatchId, $player->id->toString(), $player->locale, $message->revision, $message->isOver);

        // Changed again since: that change has a message of its own, or it was made on this very phone
        if ($push === null) {
            return;
        }

        if ($cardToken !== null) {
            $token = $cardToken->token;
            $result = $this->apnsClient->sendLiveCard($token, $cardToken->environment, $push, $expiresAt, $message->targetId);

            if ($result === PushDeliveryResult::DeadToken || ($result === PushDeliveryResult::Delivered && $push->event === LiveCardEvent::End)) {
                $this->messageBus->dispatch(new RemoveLiveCardToken($message->targetId, $token));
            }
        } elseif ($device !== null) {
            $token = $device->token;
            $result = $this->fcmClient->sendLiveCard($token, $push, $expiresAt, $message->targetId);

            if ($result === PushDeliveryResult::DeadToken) {
                $this->messageBus->dispatch(new RemovePushDevice($message->targetId, $token));
            }
        } else {
            return;
        }

        if ($result === PushDeliveryResult::Transient) {
            throw new RecoverableMessageHandlingException('The push provider is busy - tried again later');
        }
    }
}
