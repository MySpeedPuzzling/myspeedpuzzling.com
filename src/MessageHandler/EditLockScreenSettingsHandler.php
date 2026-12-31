<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\PushSettings;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\EditLockScreenSettings;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PushSettingsRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class EditLockScreenSettingsHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PushSettingsRepository $pushSettingsRepository,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(EditLockScreenSettings $message): void
    {
        $settings = $this->pushSettingsRepository->find($message->playerId);

        if ($settings === null) {
            $settings = new PushSettings($this->playerRepository->get($message->playerId));
            $this->pushSettingsRepository->save($settings);
        }

        $settings->changeLockScreen($message->switches);
    }
}
