<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Message\TellYearAgo;
use SpeedPuzzling\Web\Query\GetYearAgoToTell;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/quiet-notices.md "A year ago today"
 */
#[AsMessageHandler]
readonly final class TellYearAgoHandler
{
    public function __construct(
        private GetYearAgoToTell $getYearAgoToTell,
        private NotificationRepository $notificationRepository,
        private PlayerRepository $playerRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return int how many were told
     */
    public function __invoke(TellYearAgo $message): int
    {
        $now = $this->clock->now();
        $readers = $this->getYearAgoToTell->all($now);

        foreach ($readers as $reader) {
            $this->notificationRepository->save(new Notification(
                id: Uuid::uuid7(),
                player: $this->playerRepository->get($reader->playerId),
                type: NotificationType::YearAgo,
                notifiedAt: $now,
                targetSolvingTime: $this->puzzleSolvingTimeRepository->get($reader->timeId),
            ));
        }

        return count($readers);
    }
}
