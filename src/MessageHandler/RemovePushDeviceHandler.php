<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\RemovePushDevice;
use SpeedPuzzling\Web\Repository\PushDeviceRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemovePushDeviceHandler
{
    public function __construct(
        private PushDeviceRepository $pushDeviceRepository,
    ) {
    }

    public function __invoke(RemovePushDevice $message): void
    {
        $device = $this->pushDeviceRepository->find($message->deviceId);

        // The app may have sent a fresh token since - that one is alive
        if ($device === null || $device->token !== $message->token) {
            return;
        }

        $this->pushDeviceRepository->delete($device);
    }
}
