<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PushDevice;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\RegisterPushDevice;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PushDeviceRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One row per installation (docs/features/mobile-apps/push-notifications.md "Devices"): a known installation takes the
 * new token and whoever is signed in now; a token that turns up on another installation leaves its old row (a restored
 * phone backup carries the installation id of the old phone, the token is the device's own).
 */
#[AsMessageHandler]
readonly final class RegisterPushDeviceHandler
{
    // A player rarely has more; a row nobody removed (a phone given away without signing out) goes first
    public const int MAX_PHONES_PER_PLAYER = 10;

    public function __construct(
        private PlayerRepository $playerRepository,
        private PushDeviceRepository $pushDeviceRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(RegisterPushDevice $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $now = $this->clock->now();

        $device = $this->pushDeviceRepository->findByInstallationId($message->installationId);
        $sameToken = $this->pushDeviceRepository->findByToken($message->token);

        if ($sameToken !== null && $sameToken !== $device) {
            $this->pushDeviceRepository->delete($sameToken);
        }

        if ($device === null) {
            foreach (array_slice($this->pushDeviceRepository->findAllOfPlayer($message->playerId), self::MAX_PHONES_PER_PLAYER - 1) as $oldest) {
                if ($oldest !== $sameToken) {
                    $this->pushDeviceRepository->delete($oldest);
                }
            }

            $this->pushDeviceRepository->save(new PushDevice(
                id: Uuid::uuid7(),
                player: $player,
                installationId: $message->installationId,
                platform: $message->platform,
                token: $message->token,
                environment: $message->environment,
                appVersion: $message->appVersion,
                createdAt: $now,
                lastSeenAt: $now,
            ));

            return;
        }

        $device->refresh($player, $message->platform, $message->token, $message->environment, $message->appVersion, $now);
    }
}
