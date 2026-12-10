<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\InvalidResultCommentText;
use SpeedPuzzling\Web\Exceptions\ResultCommentNotEditable;
use SpeedPuzzling\Web\Message\EditResultComment;
use SpeedPuzzling\Web\Repository\ResultCommentRepository;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsVisibility;
use SpeedPuzzling\Web\Value\ResultCommentText;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The author edits their comment within 15 minutes of writing it ("edited" shows) - docs/features/home-feed/
 * phase-4-comments.md "Edits and deletes". Comments must still be shown to them (flag, not opted out).
 */
#[AsMessageHandler]
readonly final class EditResultCommentHandler
{
    public function __construct(
        private ResultCommentRepository $resultCommentRepository,
        private CommentsVisibility $commentsVisibility,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(EditResultComment $message): void
    {
        $comment = $this->resultCommentRepository->get($message->commentId);
        $now = $this->clock->now();

        if (
            $comment->isWrittenBy($message->playerId) === false
            || $comment->isEditableAt($now) === false
            || $this->commentsVisibility->forReceiver($comment->player) === false
        ) {
            throw new ResultCommentNotEditable();
        }

        $comment->edit(ResultCommentText::tryFrom($message->text) ?? throw new InvalidResultCommentText(), $now);
    }
}
