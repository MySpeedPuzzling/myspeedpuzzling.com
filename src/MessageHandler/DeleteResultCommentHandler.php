<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\ResultCommentNotFound;
use SpeedPuzzling\Web\Message\DeleteResultComment;
use SpeedPuzzling\Web\Repository\ResultCommentRepository;
use SpeedPuzzling\Web\Value\ResultCommentDeletedBy;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Delete a comment (docs/features/home-feed/phase-4-comments.md "Edits and deletes"): the author any time - whatever the
 * opt-out or the flag say about seeing threads (D-own-earlier) - or any registered owner of the result (also while
 * the thread is closed for verification). Soft: `deleted_at` hides it at once; the text is kept 30 days for moderation
 * only (PruneDeletedResultComments). Anybody else: not found.
 */
#[AsMessageHandler]
readonly final class DeleteResultCommentHandler
{
    public function __construct(
        private ResultCommentRepository $resultCommentRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(DeleteResultComment $message): void
    {
        $comment = $this->resultCommentRepository->get($message->commentId);

        if ($comment->isDeleted()) {
            return;
        }

        $by = match (true) {
            $comment->isWrittenBy($message->playerId) => ResultCommentDeletedBy::Author,
            in_array(strtolower($message->playerId), array_map('strtolower', $comment->solvingTime->memberPlayerIds()), true) => ResultCommentDeletedBy::Owner,
            default => throw new ResultCommentNotFound(),
        };

        $comment->delete($by, $this->clock->now());
    }
}
