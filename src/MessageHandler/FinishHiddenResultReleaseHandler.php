<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Message\FinishHiddenResultRelease;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The row goes and its owner is told (D5) - one transaction: a release retried after this never tells twice, and one
 * that broke off before it finds the result saved and comes here again.
 */
#[AsMessageHandler]
readonly final class FinishHiddenResultReleaseHandler
{
    public function __construct(
        private HiddenResultRepository $hiddenResultRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private NotificationRepository $notificationRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(FinishHiddenResultRelease $message): void
    {
        $hiddenResult = $this->hiddenResultRepository->find($message->hiddenResultId);

        if ($hiddenResult === null) {
            return;
        }

        $player = $hiddenResult->player;
        $this->hiddenResultRepository->delete($hiddenResult);

        $solvingTime = $this->puzzleSolvingTimeRepository->findById(Uuid::fromString($message->solvingTimeId));

        if ($solvingTime === null) {
            return;
        }

        $this->notificationRepository->save(new Notification(
            Uuid::uuid7(),
            $player,
            NotificationType::HiddenResultShown,
            $this->clock->now(),
            targetSolvingTime: $solvingTime,
        ));
    }
}
