<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\ResetFeedSettings;
use SpeedPuzzling\Web\Repository\FeedSettingsRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ResetFeedSettingsHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private FeedSettingsRepository $feedSettingsRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(ResetFeedSettings $message): void
    {
        $this->feedSettingsRepository->forPlayer($this->playerRepository->get($message->playerId))->reset($this->clock->now());
    }
}
