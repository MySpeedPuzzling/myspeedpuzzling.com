<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Events\NotificationCreated;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Services\Push\PushFanOut;
use SpeedPuzzling\Web\Value\PushCategory;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * A bell notification's push (docs/features/mobile-apps/push-notifications.md). Most notifications belong to players
 * without the app: the device lookup comes first and is all they cost.
 */
#[AsMessageHandler]
readonly final class PushOnNotificationCreated
{
    public const int REACTIONS_PUSH_DAYS = 30;

    public function __construct(
        private GetPushTargets $getPushTargets,
        private GetNotifications $getNotifications,
        private GetUserBlocks $getUserBlocks,
        private PlayerRepository $playerRepository,
        private PushComposer $pushComposer,
        private PushFanOut $pushFanOut,
        private RateLimiterFactoryInterface $pushReactionsPerResultLimiter,
        private RateLimiterFactoryInterface $pushReactionsPerPlayerLimiter,
        private RateLimiterFactoryInterface $pushCommentsPerResultLimiter,
        private RateLimiterFactoryInterface $pushCommentsPerPlayerLimiter,
        private RateLimiterFactoryInterface $pushQaPerQuestionLimiter,
        private RateLimiterFactoryInterface $pushQaPerPlayerLimiter,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(NotificationCreated $event): void
    {
        $playerId = $event->playerId->toString();
        $deviceIds = $this->getPushTargets->devicesFor($playerId, PushCategory::ofNotificationType($event->type));

        if ($deviceIds === []) {
            return;
        }

        $notification = $this->getNotifications->oneForPlayer($playerId, $event->notificationId->toString());

        // Its target is gone already (a withdrawn request, a deleted time), or it was read in the meantime
        if ($notification === null || $notification->readAt !== null) {
            return;
        }

        // The worker has no viewer, so the read model hid nobody: a push never names a player the reader blocks
        $blocked = $this->getUserBlocks->blockedEitherWay($playerId, self::namedPlayerIds($notification));

        if ($blocked !== []) {
            return;
        }

        if ($event->type === NotificationType::ResultReactions && $this->reactionPushAllowed($playerId, $notification) === false) {
            return;
        }

        if (in_array($event->type, [NotificationType::ResultComments, NotificationType::ResultCommentReplies], true) && $this->commentPushAllowed($playerId, $notification) === false) {
            return;
        }

        if (in_array($event->type, [NotificationType::PuzzleQuestionAsked, NotificationType::PuzzleQuestionAnswered], true) && $this->puzzleQaPushAllowed($playerId, $event->type, $notification) === false) {
            return;
        }

        $message = $this->pushComposer->forNotification(
            $notification,
            $event->notificationId->toString(),
            $this->playerRepository->get($playerId)->locale,
        );

        if ($message !== null) {
            $this->pushFanOut->send($playerId, $deviceIds, $message, $event->type, $event->notificationId->toString());
        }
    }

    /**
     * A reactions row pushes on its creation and on every reopen - but at most once per result per 6 hours and 8 times
     * a day per player, and only for results of the last 30 days: applause on an old result goes to the bell only
     * (docs/features/home-feed/phase-3-reactions-share.md D-push-batch)
     */
    private function reactionPushAllowed(string $playerId, PlayerNotification $notification): bool
    {
        if ($notification->resultTrackedAt === null || $notification->resultTimeId === null) {
            return false;
        }

        if ($notification->resultTrackedAt < $this->clock->now()->modify('-' . self::REACTIONS_PUSH_DAYS . ' days')) {
            return false;
        }

        if ($this->pushReactionsPerResultLimiter->create($playerId . '|' . strtolower($notification->resultTimeId))->consume()->isAccepted() === false) {
            return false;
        }

        return $this->pushReactionsPerPlayerLimiter->create($playerId)->consume()->isAccepted();
    }

    /**
     * A comments row pushes on its creation and on every reopen - at most once per result per 10 minutes (the bell row
     * carries the rest) and 20 times a day per player; old results too - a comment is a person talking to you
     * (docs/features/home-feed/phase-4-comments.md D-old-push)
     */
    private function commentPushAllowed(string $playerId, PlayerNotification $notification): bool
    {
        if ($notification->resultTimeId === null) {
            return false;
        }

        if ($this->pushCommentsPerResultLimiter->create($playerId . '|' . strtolower($notification->resultTimeId))->consume()->isAccepted() === false) {
            return false;
        }

        return $this->pushCommentsPerPlayerLimiter->create($playerId)->consume()->isAccepted();
    }

    /**
     * Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Notifications"): an "answered" row pushes at most once per
     * question per 10 minutes (the bell row carries the rest); every Q&A push counts toward 20 a day per player (asks
     * are capped by the routing at 2 a week anyway)
     */
    private function puzzleQaPushAllowed(string $playerId, NotificationType $type, PlayerNotification $notification): bool
    {
        if ($notification->qaQuestionId === null) {
            return false;
        }

        if (
            $type === NotificationType::PuzzleQuestionAnswered
            && $this->pushQaPerQuestionLimiter->create($playerId . '|' . strtolower($notification->qaQuestionId))->consume()->isAccepted() === false
        ) {
            return false;
        }

        return $this->pushQaPerPlayerLimiter->create($playerId)->consume()->isAccepted();
    }

    /**
     * Everybody the bell row may name.
     *
     * @return list<string>
     */
    private static function namedPlayerIds(PlayerNotification $notification): array
    {
        $ids = [
            $notification->targetPlayerId,
            $notification->fromPlayerId,
            $notification->toPlayerId,
            $notification->ownerPlayerId,
            $notification->ratingOtherPlayerId,
            $notification->conversationInitiatorId,
            $notification->reactionNamedPlayerId,
            $notification->commentNamedPlayerId,
        ];

        foreach ($notification->players ?? [] as $puzzler) {
            $ids[] = $puzzler->playerId;
        }

        return array_values(array_unique(array_filter($ids, static fn (null|string $id): bool => $id !== null)));
    }
}
