<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\RemoveOwnPushDevice;
use SpeedPuzzling\Web\Repository\LiveCardTokenRepository;
use SpeedPuzzling\Web\Repository\PushDeviceRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemoveOwnPushDeviceHandler
{
    public function __construct(
        private PushDeviceRepository $pushDeviceRepository,
        private LiveCardTokenRepository $liveCardTokenRepository,
    ) {
    }

    public function __invoke(RemoveOwnPushDevice $message): void
    {
        $device = $this->pushDeviceRepository->find($message->deviceId);

        // Only one's own phone - anything else is quietly nothing
        if ($device === null || $device->player->id->toString() !== $message->playerId) {
            return;
        }

        $this->pushDeviceRepository->delete($device);

        foreach ($this->liveCardTokenRepository->findAllOfInstallation($device->installationId) as $token) {
            $this->liveCardTokenRepository->delete($token);
        }
    }
}
