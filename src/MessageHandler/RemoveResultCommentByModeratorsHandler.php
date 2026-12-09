<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ModerationAction;
use SpeedPuzzling\Web\Exceptions\ResultCommentNotFound;
use SpeedPuzzling\Web\Message\RemoveResultCommentByModerators;
use SpeedPuzzling\Web\Repository\ModerationActionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\ResultCommentRepository;
use SpeedPuzzling\Web\Value\ModerationActionType;
use SpeedPuzzling\Web\Value\ResultCommentDeletedBy;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Remove" by an admin (docs/features/home-feed/phase-4-comments.md D-moderators): a soft delete by the moderators - the
 * 30-day retention applies - and a line on the author's moderation history. Only admins (checked here too).
 */
#[AsMessageHandler]
readonly final class RemoveResultCommentByModeratorsHandler
{
    public function __construct(
        private ResultCommentRepository $resultCommentRepository,
        private PlayerRepository $playerRepository,
        private ModerationActionRepository $moderationActionRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RemoveResultCommentByModerators $message): void
    {
        $admin = $this->playerRepository->get($message->adminId);

        if ($admin->isAdmin === false) {
            throw new ResultCommentNotFound();
        }

        $comment = $this->resultCommentRepository->get($message->commentId);

        if ($comment->deletedBy === ResultCommentDeletedBy::Moderator) {
            return;
        }

        $now = $this->clock->now();
        // Already deleted by its author or an owner: the moderators' removal is still recorded
        if ($comment->isDeleted() === false) {
            $comment->delete(ResultCommentDeletedBy::Moderator, $now);
        }

        $this->moderationActionRepository->save(new ModerationAction(
            id: Uuid::uuid7(),
            targetPlayer: $comment->player,
            admin: $admin,
            actionType: ModerationActionType::ResultCommentRemoved,
            performedAt: $now,
            reason: trim(sprintf('Result %s, comment %s.%s', $comment->solvingTime->id->toString(), $comment->id->toString(), $message->reportId !== null ? ' Report ' . $message->reportId . '.' : '')),
        ));
    }
}
