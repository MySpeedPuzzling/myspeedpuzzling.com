<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\SignOutPushDevice;
use SpeedPuzzling\Web\Repository\LiveCardTokenRepository;
use SpeedPuzzling\Web\Repository\PushDeviceRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SignOutPushDeviceHandler
{
    public function __construct(
        private PushDeviceRepository $pushDeviceRepository,
        private LiveCardTokenRepository $liveCardTokenRepository,
    ) {
    }

    public function __invoke(SignOutPushDevice $message): void
    {
        // Its lock screen cards, and with them the secret of the app's own calls
        foreach ($this->liveCardTokenRepository->findAllOfInstallation($message->installationId) as $token) {
            if ($token->player->id->toString() === $message->playerId) {
                $this->liveCardTokenRepository->delete($token);
            }
        }

        $device = $this->pushDeviceRepository->findByInstallationId($message->installationId);

        // Only the player's own: the installation cookie is the app's, but a stale one must not sign out somebody else
        if ($device === null || $device->player->id->toString() !== $message->playerId) {
            return;
        }

        $this->pushDeviceRepository->delete($device);
    }
}
