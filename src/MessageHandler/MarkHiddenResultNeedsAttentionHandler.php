<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Message\MarkHiddenResultNeedsAttention;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A refused release waits for its owner, who is told once - on the change from waiting (a second refusal of "Show
 * now" tells nothing new).
 */
#[AsMessageHandler]
readonly final class MarkHiddenResultNeedsAttentionHandler
{
    public function __construct(
        private HiddenResultRepository $hiddenResultRepository,
        private NotificationRepository $notificationRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(MarkHiddenResultNeedsAttention $message): void
    {
        $hiddenResult = $this->hiddenResultRepository->find($message->hiddenResultId);

        if ($hiddenResult === null || $hiddenResult->needsAttention($message->failure) === false) {
            return;
        }

        $this->notificationRepository->save(new Notification(
            Uuid::uuid7(),
            $hiddenResult->player,
            NotificationType::HiddenResultNeedsAttention,
            $this->clock->now(),
            targetHiddenResult: $hiddenResult,
        ));
    }
}
