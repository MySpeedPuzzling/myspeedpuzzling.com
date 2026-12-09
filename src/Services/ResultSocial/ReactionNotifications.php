<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultSocial;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\FeedSettingsRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Results\ResultSocial\ReactableResult;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The bell row of reactions on a result (docs/features/home-feed/phase-3-reactions-share.md "ResultReactions"): ONE row
 * per (receiver, result), ever - a new reaction moves it to the top and makes it unread again, so the bell never shows
 * two lines about one result. The row stores no actor (a block of one applauder would hide every later reaction); its
 * text is built when it is read, from the counts of that moment.
 *
 * Receivers: the tracker and every registered member, never the reactor; each only with the flag on for them (admins
 * while dark), "Reactions to my results" not off, and no block between them and the reactor in either direction - a
 * blocked reactor creates, bumps and reopens nothing. One reactor bumps a result's row at most once a day
 * (`reaction_notify_per_reactor`), so toggling on/off/on never keeps re-marking the owner's bell unread.
 */
readonly final class ReactionNotifications
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private NotificationRepository $notificationRepository,
        private FeedSettingsRepository $feedSettingsRepository,
        private GetUserBlocks $getUserBlocks,
        private ReactionsVisibility $reactionsVisibility,
        private RateLimiterFactoryInterface $reactionNotifyPerReactorLimiter,
        private ClockInterface $clock,
    ) {
    }

    public function reacted(ReactableResult $result, string $reactorId): void
    {
        $receivers = array_values(array_filter(
            $result->ownerIds(),
            static fn (string $id): bool => $id !== strtolower($reactorId),
        ));

        if ($receivers === []) {
            return;
        }

        $blocked = array_map('strtolower', $this->getUserBlocks->blockedEitherWay($reactorId, $receivers));
        $receivers = array_values(array_diff($receivers, $blocked));

        if ($receivers === []) {
            return;
        }

        $receivers = array_values(array_filter($receivers, function (string $receiverId): bool {
            $receiver = $this->playerRepository->get($receiverId);

            // The flag for them and not opted out of applause (docs/features/home-feed/phase-4-comments.md)
            if ($this->reactionsVisibility->forReceiver($receiver) === false) {
                return false;
            }

            return $this->feedSettingsRepository->find($receiverId)->notifyReactions ?? true;
        }));

        if ($receivers === []) {
            return;
        }

        // At most once a day per reactor and result - the counts in the text are read live anyway
        if ($this->reactionNotifyPerReactorLimiter->create(strtolower($reactorId) . '|' . strtolower($result->timeId))->consume()->isAccepted() === false) {
            return;
        }

        $now = $this->clock->now();
        $solvingTime = null;

        foreach ($receivers as $receiverId) {
            $existing = $this->notificationRepository->findForSolvingTime($receiverId, NotificationType::ResultReactions, $result->timeId);

            if ($existing !== null) {
                $existing->happenedAgain($now);

                continue;
            }

            $solvingTime ??= $this->puzzleSolvingTimeRepository->get($result->timeId);

            $this->notificationRepository->save(new Notification(
                id: Uuid::uuid7(),
                player: $this->playerRepository->get($receiverId),
                type: NotificationType::ResultReactions,
                notifiedAt: $now,
                targetSolvingTime: $solvingTime,
            ));
        }
    }
}
