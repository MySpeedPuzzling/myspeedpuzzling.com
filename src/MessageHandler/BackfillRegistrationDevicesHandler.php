<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\BackfillRegistrationDevices;
use SpeedPuzzling\Web\Query\GetRegistrationUserAgents;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\ClientDevice;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Returns how many players got their device.
 */
#[AsMessageHandler]
readonly final class BackfillRegistrationDevicesHandler
{
    public function __construct(
        private GetRegistrationUserAgents $getRegistrationUserAgents,
        private PlayerRepository $playerRepository,
    ) {
    }

    public function __invoke(BackfillRegistrationDevices $message): int
    {
        $userAgents = $this->getRegistrationUserAgents->ofPlayersWithoutDevice();

        foreach ($userAgents as $playerId => $userAgent) {
            $this->playerRepository->get($playerId)->registeredOn(ClientDevice::fromUserAgent($userAgent));
        }

        return count($userAgents);
    }
}
