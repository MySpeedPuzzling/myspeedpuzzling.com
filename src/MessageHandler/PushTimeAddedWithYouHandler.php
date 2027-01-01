<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Message\PushTimeAddedWithYou;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Services\Push\PushFanOut;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * "Anna added your shared result for …" on the phone of everybody else in the pair or team (docs/features/mobile-apps/
 * push-notifications.md "A result added with you"). Everything is asked when it is sent: the result may be gone or changed by
 * then, the row read, somebody blocked. The bell row stays whatever is answered here.
 */
#[AsMessageHandler]
readonly final class PushTimeAddedWithYouHandler
{
    /** A result solved longer ago is told in the bell only */
    public const int NEWS_DAYS = 7;

    public function __construct(
        private GetPushTargets $getPushTargets,
        private GetNotifications $getNotifications,
        private GetUserBlocks $getUserBlocks,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private PlayerRepository $playerRepository,
        private PushComposer $pushComposer,
        private PushFanOut $pushFanOut,
        private RateLimiterFactoryInterface $pushAddedWithYouLimiter,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(PushTimeAddedWithYou $message): void
    {
        $playerIds = $this->getPushTargets->playersWithCategoryOn(array_keys($message->notificationIds), PushCategory::AddedWithYou);

        if ($playerIds === []) {
            return;
        }

        try {
            $solvingTime = $this->puzzleSolvingTimeRepository->get($message->solvingTimeId->toString());
        } catch (PuzzleSolvingTimeNotFound) {
            // Deleted in the meantime
            return;
        }

        foreach ($playerIds as $playerId) {
            if ($message->wasHidden || $this->isOldNews($solvingTime, $playerId) === false) {
                $this->push($playerId, $message->notificationIds[$playerId], $solvingTime);
            }
        }
    }

    private function push(string $playerId, string $notificationId, PuzzleSolvingTime $solvingTime): void
    {
        $members = $solvingTime->memberPlayerIds();

        if (in_array($playerId, $members, true) === false) {
            return;
        }

        $notification = $this->getNotifications->oneForPlayer($playerId, $notificationId);

        if ($notification === null || $notification->readAt !== null) {
            return;
        }

        if ($this->getUserBlocks->blockedEitherWay($playerId, array_values(array_diff($members, [$playerId]))) !== []) {
            return;
        }

        $push = $this->pushComposer->forNotification($notification, $notificationId, $this->playerRepository->get($playerId)->locale);

        if ($push === null) {
            return;
        }

        // Asked after the rest: a result nobody is told about takes nobody's place
        if ($this->pushAddedWithYouLimiter->create($playerId . '|' . $solvingTime->player?->id->toString())->consume()->isAccepted() === false) {
            return;
        }

        $this->pushFanOut->send(
            $playerId,
            $this->getPushTargets->devicesFor($playerId, PushCategory::AddedWithYou),
            $push,
            NotificationType::TimeAddedWithYou,
            $notificationId,
        );
    }

    /**
     * No day is no old day. Known to its month or year only, it is old once that month or year is
     */
    private function isOldNews(PuzzleSolvingTime $solvingTime, string $playerId): bool
    {
        if ($solvingTime->finishedAt === null) {
            return false;
        }

        $lastDay = match ($solvingTime->datePrecision()) {
            DatePrecision::Day => $solvingTime->finishedAt->format('Y-m-d'),
            DatePrecision::Month => $solvingTime->finishedAt->format('Y-m-t'),
            DatePrecision::Year => $solvingTime->finishedAt->format('Y-12-31'),
        };

        $player = $this->playerRepository->get($playerId);

        return $lastDay < $this->clock->now()
            ->setTimezone(TimezoneIdentifier::daysOf($player->timezone, $player->country))
            ->modify('-' . self::NEWS_DAYS . ' days')
            ->format('Y-m-d');
    }
}
