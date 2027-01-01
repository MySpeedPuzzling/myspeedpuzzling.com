<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Message\TellPortionOfYearAgo;
use SpeedPuzzling\Web\Query\GetYearAgoToTell;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Results\YearAgoToTell;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Who they are was read before this transaction began: asked again whether they are still to be told
 */
#[AsMessageHandler]
readonly final class TellPortionOfYearAgoHandler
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
    public function __invoke(TellPortionOfYearAgo $message): int
    {
        $now = $this->clock->now();
        $untold = array_flip($this->getYearAgoToTell->untold(array_map(static fn (YearAgoToTell $reader): string => $reader->playerId, $message->readers), $now));
        $told = 0;

        foreach ($message->readers as $reader) {
            if (isset($untold[$reader->playerId]) === false) {
                continue;
            }

            try {
                $result = $this->puzzleSolvingTimeRepository->get($reader->timeId);
            } catch (PuzzleSolvingTimeNotFound) {
                // Deleted since it was read
                continue;
            }

            $this->notificationRepository->save(new Notification(
                id: Uuid::uuid7(),
                player: $this->playerRepository->get($reader->playerId),
                type: NotificationType::YearAgo,
                notifiedAt: $now,
                targetSolvingTime: $result,
            ));
            $told++;
        }

        return $told;
    }
}
