<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ResultComment;
use SpeedPuzzling\Web\Exceptions\InvalidResultCommentText;
use SpeedPuzzling\Web\Exceptions\ResultNotCommentable;
use SpeedPuzzling\Web\Message\AddResultComment;
use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\ResultCommentReadRepository;
use SpeedPuzzling\Web\Repository\ResultCommentRepository;
use SpeedPuzzling\Web\Services\ResultSocial\CommentNotifications;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsVisibility;
use SpeedPuzzling\Web\Value\ResultCommentText;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A comment or a reply on a result (docs/features/home-feed/phase-4-comments.md "Who may comment"). Every rule is checked
 * again here, under the result's lock: the result is one the author can open and commentable, no owner opted out, the
 * author not opted out nor muted, a reply's parent a live top-level comment of the same result the author can see.
 * Anything else is the not-found answer - before anything is written. A blocked author's comment on the blocker's
 * result is accepted the same way (the shadow rule - only its author ever sees it, nobody is told). Writing is reading:
 * the author's read mark of the thread moves to now ("Unread mark"; same lock as MarkResultCommentsRead).
 */
#[AsMessageHandler]
readonly final class AddResultCommentHandler
{
    public function __construct(
        private GetReactableResult $getReactableResult,
        private GetResultComments $getResultComments,
        private PlayerRepository $playerRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private ResultCommentRepository $resultCommentRepository,
        private ResultCommentReadRepository $resultCommentReadRepository,
        private CommentsVisibility $commentsVisibility,
        private CommentNotifications $commentNotifications,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(AddResultComment $message): void
    {
        $result = $this->getReactableResult->forViewer([$message->solvingTimeId], $message->playerId)[strtolower($message->solvingTimeId)] ?? null;

        if ($result === null || $result->canBeCommentedOnBy($message->playerId) === false) {
            throw new ResultNotCommentable();
        }

        $author = $this->playerRepository->get($message->playerId);
        $now = $this->clock->now();

        if ($this->commentsVisibility->forReceiver($author) === false || $author->isMessagingMuted($now)) {
            throw new ResultNotCommentable();
        }

        $text = ResultCommentText::tryFrom($message->text) ?? throw new InvalidResultCommentText();
        $parent = null;
        $replyTo = null;

        if ($message->parentId !== null) {
            $shown = $this->getResultComments->shownTo($message->parentId, $message->playerId);

            if ($shown === null || strtolower($shown['time_id']) !== $result->timeId) {
                throw new ResultNotCommentable();
            }

            $parent = $this->resultCommentRepository->get($shown['id']);

            // One level: a reply to a reply goes under the same top-level comment - which the author must be shown too
            if ($parent->parent !== null) {
                $replyTo = $parent;
                $parent = $parent->parent;

                if ($this->getResultComments->shownTo($parent->id->toString(), $message->playerId) === null) {
                    throw new ResultNotCommentable();
                }
            }
        }

        $solvingTime = $this->puzzleSolvingTimeRepository->get($result->timeId);
        $comment = new ResultComment(
            id: Uuid::fromString($message->commentId),
            solvingTime: $solvingTime,
            player: $author,
            content: $text->value,
            createdAt: $now,
            parent: $parent,
            replyTo: $replyTo,
        );

        $this->resultCommentRepository->save($comment);
        $this->resultCommentReadRepository->readUpTo($author, $solvingTime, $now);
        $this->commentNotifications->commented($result, $comment);
    }
}
