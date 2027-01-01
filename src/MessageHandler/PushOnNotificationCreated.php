<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Services\StopwatchTogether;
use DateTimeImmutable;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Events\NotificationCreated;
use SpeedPuzzling\Web\Message\PushCatalogueDecisions;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SentPushRepository;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Services\Push\PushFanOut;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\PushMessage;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetRoundCard;
use SpeedPuzzling\Web\Query\GetRoundCardPhones;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Services\LiveCard\LiveCardPushSwitch;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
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
        private CompetitionParticipantRepository $participantRepository,
        private PushComposer $pushComposer,
        private PushFanOut $pushFanOut,
        private SentPushRepository $sentPushRepository,
        private RateLimiterFactoryInterface $pushReactionsPerPlayerLimiter,
        private RateLimiterFactoryInterface $pushCommentsPerResultLimiter,
        private RateLimiterFactoryInterface $pushCommentsPerPlayerLimiter,
        private RateLimiterFactoryInterface $pushQaPerQuestionLimiter,
        private RateLimiterFactoryInterface $pushQaPerPlayerLimiter,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
        private NotificationRepository $notificationRepository,
        private GetRoundCard $getRoundCard,
        private GetRoundCardPhones $getRoundCardPhones,
        private LiveCardPushSwitch $liveCardPushSwitch,
        private StopwatchTogether $stopwatchTogether,
    ) {
    }

    public function __invoke(NotificationCreated $event): void
    {
        $playerId = $event->playerId->toString();
        $deviceIds = $this->getPushTargets->devicesFor($playerId, PushCategory::ofNotificationType($event->type));

        if ($deviceIds === []) {
            return;
        }

        $notificationIds = array_map(static fn (UuidInterface $id): string => $id->toString(), $event->notificationIds());

        // A moderator goes through many suggestions in a row: their push waits until it is quiet, one for all of them
        if ($event->type->isCatalogueDecision()) {
            $this->messageBus->dispatch(
                new PushCatalogueDecisions($playerId, max($notificationIds)),
                [new DelayStamp(PushCatalogueDecisions::DELAY_SECONDS * 1000)],
            );

            return;
        }

        // Everything of one job is written in one transaction. Rows pushed already = a worker died after that and before it said
        // so, and the job came again: nobody gets the same twenty twice (nor the next twenty)
        if (count($notificationIds) > 1 && $this->sentPushRepository->isAnyPushed($playerId, $notificationIds)) {
            return;
        }

        foreach ($notificationIds as $notificationId) {
            // The burst limit is used up: the rest of the same save would only be dropped too - the bell has them all
            if ($this->push($playerId, $deviceIds, $event->type, $notificationId) === false) {
                return;
            }
        }
    }

    /**
     * @param list<string> $deviceIds
     * @return bool false = the player gets no more pushes for now
     */
    private function push(string $playerId, array $deviceIds, NotificationType $type, string $notificationId): bool
    {
        $notification = $this->getNotifications->oneForPlayer($playerId, $notificationId);

        // Its target is gone already (a withdrawn request, a deleted time), or it was read in the meantime
        if ($notification === null || $notification->readAt !== null) {
            return true;
        }

        // The worker has no viewer, so the read model hid nobody: a push never names a player the reader blocks
        $blocked = $this->getUserBlocks->blockedEitherWay($playerId, self::namedPlayerIds($notification));

        if ($blocked !== []) {
            return true;
        }

        // The spot was taken back, or given up, before the worker came to it
        if (in_array($type, [NotificationType::SpotGiven, NotificationType::RoundStartsSoon, NotificationType::EventTomorrow, NotificationType::EventChanged], true) && $notification->participantLinkParticipantId !== null && $this->participantRepository->get($notification->participantLinkParticipantId)->isGoing() === false) {
            return true;
        }

        if ($type === NotificationType::StopwatchTogether && $this->isInvitationOpen($playerId, $notification) === false) {
            return true;
        }

        if ($type === NotificationType::ResultReactions && $this->reactionPushAllowed($playerId, $notification) === false) {
            return true;
        }

        if (in_array($type, [NotificationType::ResultComments, NotificationType::ResultCommentReplies], true) && $this->commentPushAllowed($playerId, $notification) === false) {
            return true;
        }

        if (in_array($type, [NotificationType::PuzzleQuestionAsked, NotificationType::PuzzleQuestionAnswered], true) && $this->puzzleQaPushAllowed($playerId, $type, $notification) === false) {
            return true;
        }

        if ($type === NotificationType::RoundStartsSoon) {
            $deviceIds = $this->withoutPhonesRemindedByCard($playerId, $deviceIds, $notificationId);
        }

        $player = $this->playerRepository->get($playerId);
        $message = ($type === NotificationType::ResultReactions ? $this->allApplause($player, $notification->notifiedAt) : null)
            ?? $this->pushComposer->forNotification($notification, $notificationId, $player->locale);

        if ($message !== null) {
            return $this->pushFanOut->send($playerId, $deviceIds, $message, $type, $notificationId);
        }

        return true;
    }

    /**
     * Joined, switched off or not theirs to see since the line was written. Taken off the list, deleted, too late to join or a block:
     * then the line itself is gone
     */
    private function isInvitationOpen(string $playerId, PlayerNotification $notification): bool
    {
        $player = $this->playerRepository->get($playerId);

        return $notification->stopwatchInvitation?->isJoined === false
            && $player->allowStopwatchInvitations
            && $this->stopwatchTogether->isOnFor($player);
    }

    /**
     * An iPhone whose lock screen gets the round's card hears "Your round starts soon" from it (LookAtRoundCard): one alert, never two.
     * Android's card says nothing aloud, so its phones keep this push
     *
     * @param list<string> $deviceIds
     * @return list<string>
     */
    private function withoutPhonesRemindedByCard(string $playerId, array $deviceIds, string $notificationId): array
    {
        $roundId = $this->liveCardPushSwitch->isOn ? $this->notificationRepository->find($notificationId)?->targetCompetitionRound?->id->toString() : null;

        if ($roundId === null) {
            return $deviceIds;
        }

        $byCard = $this->getRoundCardPhones->remindedByCard($deviceIds);

        return $byCard === [] || $this->getRoundCard->people($roundId, [$playerId]) === []
            ? $deviceIds
            : array_values(array_diff($deviceIds, $byCard));
    }

    /**
     * A reactions row pushes on its creation and on every reopen - but the player hears of applause at most once in three
     * hours, and only for results of the last 30 days: applause on an old result goes to the bell only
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

        return $this->pushReactionsPerPlayerLimiter->create($playerId)->consume()->isAccepted();
    }

    /**
     * Several finishes applauded since the player last looked: one note for all of them, in place of the one before. Those of the
     * player's own month, as the bell's newest row - a number that grew for months would say nothing. Null = it is one finish,
     * with a text and a page of its own
     */
    private function allApplause(Player $player, DateTimeImmutable $notifiedAt): null|PushMessage
    {
        $playerId = $player->id->toString();
        $month = $notifiedAt->setTimezone(TimezoneIdentifier::daysOf($player->timezone, $player->country))->modify('first day of this month')->setTime(0, 0);
        $finishes = $this->getNotifications->unreadApplause($playerId, $month);

        if (count($finishes) < 2) {
            return null;
        }

        $people = $this->getNotifications->peopleOfFolds($playerId, ['applause' => $finishes])['applause'] ?? null;

        return $people === null ? null : $this->pushComposer->forApplause($people, count($finishes), $player->locale);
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
            $notification->stopwatchInvitation?->ownerId,
        ];

        foreach ($notification->players ?? [] as $puzzler) {
            $ids[] = $puzzler->playerId;
        }

        return array_values(array_unique(array_filter($ids, static fn (null|string $id): bool => $id !== null)));
    }
}
