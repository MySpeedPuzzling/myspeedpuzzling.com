<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\FeedEvent;
use SpeedPuzzling\Web\Message\ShowFeedPlayer;
use SpeedPuzzling\Web\Repository\FeedSettingsRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ShowFeedPlayerHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private FeedSettingsRepository $feedSettingsRepository,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(ShowFeedPlayer $message): void
    {
        $settings = $this->feedSettingsRepository->forPlayer($this->playerRepository->get($message->playerId));
        $hiddenId = null;

        if ($message->position !== null) {
            $hiddenId = $settings->hiddenPlayerIds[$message->position] ?? null;
        } elseif ($message->feedEventId !== null && Uuid::isValid($message->feedEventId)) {
            $hiddenId = $this->entityManager->find(FeedEvent::class, $message->feedEventId)?->actor?->id->toString();
        }

        if ($hiddenId !== null) {
            $settings->showPlayer($hiddenId, $this->clock->now());
        }
    }
}
