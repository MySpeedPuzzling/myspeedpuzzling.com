<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\PushSettings;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\SwitchOnPushCategory;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PushSettingsRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SwitchOnPushCategoryHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PushSettingsRepository $pushSettingsRepository,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(SwitchOnPushCategory $message): void
    {
        $settings = $this->pushSettingsRepository->find($message->playerId);

        if ($settings === null) {
            $settings = new PushSettings($this->playerRepository->get($message->playerId));
            $this->pushSettingsRepository->save($settings);
        }

        $settings->switchOnUnlessTurnedOff($message->category);
    }
}
