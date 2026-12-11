<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\MarkResultCommentsRead;
use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\ResultCommentReadRepository;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The thread was in view (docs/features/home-feed/phase-4-comments.md "Unread mark"): the player's read mark moves to
 * now - only for a participant of the thread (a registered owner of the result, or a player who wrote a comment on it),
 * only on a result the player may open; anybody else gets no row. Their bell rows of the thread are read too, so the
 * bell and the mark agree. Idempotent: the mark only moves forward, a read bell row keeps its read time.
 */
#[AsMessageHandler]
readonly final class MarkResultCommentsReadHandler
{
    public function __construct(
        private GetReactableResult $getReactableResult,
        private GetResultComments $getResultComments,
        private PlayerRepository $playerRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private ResultCommentReadRepository $resultCommentReadRepository,
        private NotificationRepository $notificationRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(MarkResultCommentsRead $message): void
    {
        $result = $this->getReactableResult->forViewer([$message->solvingTimeId], $message->playerId)[strtolower($message->solvingTimeId)] ?? null;

        if ($result === null) {
            return;
        }

        if ($result->isOwnedBy($message->playerId) === false && $this->getResultComments->hasCommentedOn($result->timeId, $message->playerId) === false) {
            return;
        }

        $now = $this->clock->now();

        $this->resultCommentReadRepository->readUpTo(
            $this->playerRepository->get($message->playerId),
            $this->puzzleSolvingTimeRepository->get($result->timeId),
            $now,
        );

        foreach ([NotificationType::ResultComments, NotificationType::ResultCommentReplies] as $type) {
            $this->notificationRepository->findForSolvingTime($message->playerId, $type, $result->timeId)?->readBy($now);
        }
    }
}
