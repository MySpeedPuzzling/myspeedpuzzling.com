<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultSocial;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\ResultComment;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\FeedSettingsRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\ResultSocial\ReactableResult;
use SpeedPuzzling\Web\Value\NotificationType;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;

/**
 * The bell rows of comments (docs/features/home-feed/phase-4-comments.md "Notifications"): ONE row per (receiver,
 * result) and type, ever - every new comment moves it to the top and makes it unread again. No actor stored; the text
 * is built when it is read.
 *
 * - A shadowed comment (its author blocked by any registered owner) notifies nobody - no row, no reopen, for anybody.
 * - ResultComments: every registered owner but the commenter, with comments shown to them (flag, not opted out),
 *   "Comments on my results" on, no block either way with the commenter.
 * - ResultCommentReplies (a reply only): the parent's author and everybody who replied under it before, minus the
 *   replier and minus the owners who got the ResultComments row for this comment, who may still open the result
 *   (PrivateProfileAccess::sqlResultOpenTo), with "Replies to my comments" on and the same checks.
 */
readonly final class CommentNotifications
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private NotificationRepository $notificationRepository,
        private FeedSettingsRepository $feedSettingsRepository,
        private GetUserBlocks $getUserBlocks,
        private CommentsVisibility $commentsVisibility,
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function commented(ReactableResult $result, ResultComment $comment): void
    {
        $authorId = $comment->player->id->toString();
        $owners = $result->ownerIds();

        // The shadow rule: shown to its author only, so nobody is told
        if (array_intersect(array_map('strtolower', $this->getUserBlocks->blockersOf([$authorId])), $owners) !== []) {
            return;
        }

        $ownerReceivers = $this->receivers(
            array_values(array_diff($owners, [$authorId])),
            $authorId,
            static fn (null|bool $commentsOn, null|bool $repliesOn): bool => $commentsOn ?? true,
        );

        $now = $this->clock->now();

        foreach ($ownerReceivers as $receiverId) {
            $this->notify($receiverId, NotificationType::ResultComments, $comment, $now);
        }

        if ($comment->parent === null) {
            return;
        }

        $parentId = $comment->parent->id->toString();
        /** @var list<string> $participants */
        $participants = $this->database->executeQuery(<<<SQL
SELECT DISTINCT player_id::text
FROM result_comment
WHERE (id = :parentId OR parent_id = :parentId)
    AND deleted_at IS NULL
    AND id <> :commentId
SQL, [
            'parentId' => $parentId,
            'commentId' => $comment->id->toString(),
        ])->fetchFirstColumn();

        $replyReceivers = $this->receivers(
            $this->whoMayOpen(
                $comment->solvingTime->id->toString(),
                array_values(array_diff(array_map('strtolower', $participants), [$authorId], $ownerReceivers)),
            ),
            $authorId,
            static fn (null|bool $commentsOn, null|bool $repliesOn): bool => $repliesOn ?? true,
        );

        foreach ($replyReceivers as $receiverId) {
            $this->notify($receiverId, NotificationType::ResultCommentReplies, $comment, $now);
        }
    }

    /**
     * @param list<string> $candidates
     * @param callable(null|bool, null|bool): bool $switchOn
     * @return list<string>
     */
    private function receivers(array $candidates, string $authorId, callable $switchOn): array
    {
        if ($candidates === []) {
            return [];
        }

        $blocked = array_map('strtolower', $this->getUserBlocks->blockedEitherWay($authorId, $candidates));

        return array_values(array_filter(array_diff($candidates, $blocked), function (string $receiverId) use ($switchOn): bool {
            $receiver = $this->playerRepository->get($receiverId);

            if ($this->commentsVisibility->forReceiver($receiver) === false) {
                return false;
            }

            $settings = $this->feedSettingsRepository->find($receiverId);

            return $switchOn($settings?->notifyComments, $settings?->notifyCommentReplies);
        }));
    }

    /**
     * Earlier participants who may still open the result (the result detail's rule for that player, no session): a
     * tracker who went private, or took them off the allow list, or a block since, ends their replies - the bell row
     * and the push quote the reply and name the puzzle
     *
     * @param list<string> $candidates
     * @return list<string>
     */
    private function whoMayOpen(string $timeId, array $candidates): array
    {
        if ($candidates === []) {
            return [];
        }

        $openTo = PrivateProfileAccess::sqlResultOpenTo('pst', 'reader.id');

        /** @var list<string> $open */
        $open = $this->database->executeQuery(<<<SQL
SELECT reader.id::text
FROM player reader
    INNER JOIN puzzle_solving_time pst ON pst.id = :timeId
WHERE reader.id IN (:candidates)
    AND {$openTo}
SQL, [
            'timeId' => $timeId,
            'candidates' => $candidates,
        ], [
            'candidates' => ArrayParameterType::STRING,
        ])->fetchFirstColumn();

        return array_values(array_intersect($candidates, array_map('strtolower', $open)));
    }

    private function notify(string $receiverId, NotificationType $type, ResultComment $comment, \DateTimeImmutable $now): void
    {
        $existing = $this->notificationRepository->findForSolvingTime($receiverId, $type, $comment->solvingTime->id->toString());

        if ($existing !== null) {
            $existing->happenedAgain($now);

            return;
        }

        $this->notificationRepository->save(new Notification(
            id: Uuid::uuid7(),
            player: $this->playerRepository->get($receiverId),
            type: $type,
            notifiedAt: $now,
            targetSolvingTime: $comment->solvingTime,
        ));
    }
}
