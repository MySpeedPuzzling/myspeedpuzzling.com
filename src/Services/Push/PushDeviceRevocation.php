<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Push;

use SpeedPuzzling\Web\Repository\LiveCardTokenRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PushDeviceRepository;

/**
 * A new password ends the player's pushes on every phone (docs/features/mobile-apps/push-notifications.md "Devices"): a
 * lost or sold phone, or one of somebody who knew the old password, signs out without a LogoutEvent - its row would keep
 * showing names and chat texts on that lock screen for months. The player's own app registers again on its next page.
 * Called by the handlers that set a new password, inside their transaction.
 */
final readonly class PushDeviceRevocation
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PushDeviceRepository $pushDeviceRepository,
        private LiveCardTokenRepository $liveCardTokenRepository,
    ) {
    }

    public function forgetAllPhonesOf(string $userId): void
    {
        $player = $this->playerRepository->findByUserId($userId);

        if ($player === null) {
            return;
        }

        foreach ($this->pushDeviceRepository->findAllOfPlayer($player->id->toString()) as $device) {
            $this->pushDeviceRepository->delete($device);
        }

        foreach ($this->liveCardTokenRepository->findAllOfPlayer($player->id->toString()) as $token) {
            $this->liveCardTokenRepository->delete($token);
        }
    }
}
