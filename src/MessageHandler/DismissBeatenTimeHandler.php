<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\DismissBeatenTime;
use SpeedPuzzling\Web\Repository\FeedSettingsRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class DismissBeatenTimeHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private FeedSettingsRepository $feedSettingsRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(DismissBeatenTime $message): void
    {
        if (Uuid::isValid($message->feedEventId) === false) {
            return;
        }

        $this->feedSettingsRepository
            ->forPlayer($this->playerRepository->get($message->playerId))
            ->dismissBeaten($message->feedEventId, $this->clock->now());
    }
}
