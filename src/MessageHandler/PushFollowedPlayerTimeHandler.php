<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Message\PushFollowedPlayerTime;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Services\Push\PushFanOut;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushCategory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "A puzzler you follow added a time" on the phone - only for followers who turned it on (off by default:
 * docs/features/mobile-apps/push-notifications.md). NotifyWhenPuzzleSolved already left out who blocks a member of the
 * group. A private tracker is not named: a follower on their allow list sees the name on the bell row.
 */
#[AsMessageHandler]
readonly final class PushFollowedPlayerTimeHandler
{
    public function __construct(
        private GetPushTargets $getPushTargets,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private PlayerRepository $playerRepository,
        private PushComposer $pushComposer,
        private PushFanOut $pushFanOut,
    ) {
    }

    /**
     * @throws PuzzleSolvingTimeNotFound
     */
    public function __invoke(PushFollowedPlayerTime $message): void
    {
        $playerIds = $this->getPushTargets->playersWithCategoryOn($message->playerIds, PushCategory::Followed);

        if ($playerIds === []) {
            return;
        }

        $solvingTime = $this->puzzleSolvingTimeRepository->get($message->solvingTimeId->toString());
        // A private tracker is "a puzzler"; a public one without a name is shown by their code
        $publicTracker = $solvingTime->player?->isPrivate === false ? $solvingTime->player : null;

        $members = $solvingTime->memberPlayerIds();

        foreach ($playerIds as $playerId) {
            // Their own pair/team time stands among the news about them, the others' behind the bell's line
            $isMember = in_array($playerId, $members, true);

            $this->pushFanOut->send(
                $playerId,
                $this->getPushTargets->devicesFor($playerId, PushCategory::Followed),
                $this->pushComposer->forFollowedTime(
                    $publicTracker?->name,
                    $publicTracker?->code,
                    $solvingTime->puzzle->name,
                    $this->playerRepository->get($playerId)->locale,
                    withThem: $isMember,
                ),
                $isMember ? NotificationType::TimeAddedWithYou : NotificationType::SubscribedPlayerAddedTime,
            );
        }
    }
}
