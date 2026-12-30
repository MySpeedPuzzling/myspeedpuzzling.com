<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Events\PuzzleSolved;
use SpeedPuzzling\Web\Message\PushFollowedPlayerTime;
use SpeedPuzzling\Web\Query\GetPrivateProfileViewers;
use SpeedPuzzling\Web\Query\GetSubscribedPlayers;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly final class NotifyWhenPuzzleSolved
{
    public function __construct(
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private PlayerRepository $playerRepository,
        private GetSubscribedPlayers $getSubscribedPlayers,
        private GetPrivateProfileViewers $getPrivateProfileViewers,
        private GetUserBlocks $getUserBlocks,
        private NotificationRepository $notificationRepository,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(PuzzleSolved $event): void
    {
        $solvingTime = $this->puzzleSolvingTimeRepository->get($event->puzzleSolvingTimeId->toString());

        // Several saved in one go: no bell, no push for each. A backlog marked as solved (docs/features/collections/bulk-actions.md
        // "Mark as solved") is no news at all, official times of an event (official-results.md "Several at once") still
        // come to the feed - both count everywhere else
        if ($solvingTime->createdVia === SolvingTimeSource::Bulk || $solvingTime->createdVia === SolvingTimeSource::OfficialEntry) {
            return;
        }

        // Followers of a public player get notified; of a private player only those the player
        // put on their allow list (docs/features/private-profile-allow-list.md)
        $publicPlayerIds = [];
        $subscribedPlayerIds = [];

        foreach ($solvingTime->memberPlayerIds() as $memberPlayerId) {
            if ($this->playerRepository->get($memberPlayerId)->isPrivate === false) {
                $publicPlayerIds[] = $memberPlayerId;

                continue;
            }

            $subscribedPlayerIds = [...$subscribedPlayerIds, ...$this->getPrivateProfileViewers->followersAllowedBy($memberPlayerId)];
        }

        // One subscriber gets one notification, however many of the team they follow
        if ($publicPlayerIds !== []) {
            $subscribedPlayerIds = [...$subscribedPlayerIds, ...$this->getSubscribedPlayers->ofPlayers($publicPlayerIds)];
        }

        $subscribedPlayerIds = array_values(array_unique($subscribedPlayerIds));

        if ($subscribedPlayerIds === []) {
            return;
        }

        // Nothing is created about a player for someone who blocks them - the notification shows
        // every member of the group, private or not.
        // Whoever saved the result knows about it, also when they follow their partner. The partner who follows them is
        // told: nothing else says that a result was added to their profile.
        $subscribedPlayerIds = array_values(array_diff(
            $subscribedPlayerIds,
            $this->getUserBlocks->blockersOf($solvingTime->memberPlayerIds()),
            $solvingTime->player === null ? [] : [$solvingTime->player->id->toString()],
        ));

        // "New times from puzzlers I follow" switched off: no bell row, and so no push - but a member of the group is still
        // told, as above: their own result is no news about somebody else
        $subscribedPlayerIds = array_values(array_diff(
            $subscribedPlayerIds,
            array_diff($this->getSubscribedPlayers->withFollowedTimesOff($subscribedPlayerIds), $solvingTime->memberPlayerIds()),
        ));

        if ($subscribedPlayerIds === []) {
            return;
        }

        $members = array_values(array_intersect($subscribedPlayerIds, $solvingTime->memberPlayerIds()));
        $now = $this->clock->now();

        foreach (
            [
                [NotificationType::TimeAddedWithYou, $members],
                [NotificationType::SubscribedPlayerAddedTime, array_values(array_diff($subscribedPlayerIds, $members))],
            ] as [$type, $playerIds]
        ) {
            $this->notificationRepository->addForSolvingTime($playerIds, $type, $solvingTime->id, $now);
        }

        // Their bell rows went in with SQL, past NotificationCreated - the phones of those who turned it on are asked
        // for here (docs/features/mobile-apps/push-notifications.md)
        $this->messageBus->dispatch(new PushFollowedPlayerTime($solvingTime->id, $subscribedPlayerIds));
    }
}
