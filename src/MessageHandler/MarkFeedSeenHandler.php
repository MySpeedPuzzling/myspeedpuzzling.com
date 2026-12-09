<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\MarkFeedSeen;
use SpeedPuzzling\Web\Repository\FeedSettingsRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Moves the seen mark forward only, never into the future (D20)
 */
#[AsMessageHandler]
readonly final class MarkFeedSeenHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private FeedSettingsRepository $feedSettingsRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(MarkFeedSeen $message): void
    {
        $now = $this->clock->now();
        $seenUntil = $message->seenUntil > $now ? $now : $message->seenUntil;

        $this->feedSettingsRepository
            ->forPlayer($this->playerRepository->get($message->playerId))
            ->sawUntil($seenUntil, $now);
    }
}
