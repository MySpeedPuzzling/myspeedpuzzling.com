<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\FeedEvent;
use SpeedPuzzling\Web\Message\HideFeedPlayer;
use SpeedPuzzling\Web\Repository\FeedSettingsRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The card's actor (the tracker of a pair/team result) joins the viewer's hidden players. Nothing happens for a card
 * without an actor, nor for the viewer's own card.
 */
#[AsMessageHandler]
readonly final class HideFeedPlayerHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private FeedSettingsRepository $feedSettingsRepository,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(HideFeedPlayer $message): void
    {
        if (Uuid::isValid($message->feedEventId) === false) {
            return;
        }

        $feedEvent = $this->entityManager->find(FeedEvent::class, $message->feedEventId);
        $actorId = $feedEvent?->actor?->id->toString();

        if ($actorId === null || $actorId === strtolower($message->playerId)) {
            return;
        }

        $this->feedSettingsRepository
            ->forPlayer($this->playerRepository->get($message->playerId))
            ->hidePlayer($actorId, $this->clock->now());
    }
}
