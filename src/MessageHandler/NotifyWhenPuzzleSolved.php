<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Events\PuzzleSolved;
use SpeedPuzzling\Web\Message\PushFollowedPlayerTime;
use SpeedPuzzling\Web\Message\PushTimeAddedWithYou;
use SpeedPuzzling\Web\Query\GetPrivateProfileViewers;
use SpeedPuzzling\Web\Query\GetSubscribedPlayers;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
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
        private HiddenResultRepository $hiddenResultRepository,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(PuzzleSolved $event): void
    {
        // Several saved in one go: no bell, no push for each. An import and a backlog marked as solved (docs/features/
        // collections/bulk-actions.md "Mark as solved") are no news at all, official times of an event (official-results.md
        // "Several at once") still come to the feed - all count everywhere else
        if ($event->newsworthy === false) {
            return;
        }

        $solvingTime = $this->puzzleSolvingTimeRepository->get($event->puzzleSolvingTimeId->toString());

        if ($solvingTime->createdVia === SolvingTimeSource::OfficialEntry) {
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

        // Whoever saved the result knows about it, also when they follow their partner
        $savedBy = $solvingTime->player === null ? [] : [$solvingTime->player->id->toString()];
        $subscribedPlayerIds = array_values(array_diff(array_unique($subscribedPlayerIds), $savedBy));
        // Everybody else in the group is told, whether they follow anybody or not: the result stands on their profile, and
        // nothing else says so
        $members = array_values(array_diff($solvingTime->memberPlayerIds(), $savedBy));

        if ($subscribedPlayerIds === [] && $members === []) {
            return;
        }

        // Nothing is created about a player for someone who blocks them - the notification shows
        // every member of the group, private or not
        $blockers = $this->getUserBlocks->blockersOf($solvingTime->memberPlayerIds());
        $members = array_values(array_diff($members, $blockers));
        $followers = array_values(array_diff($subscribedPlayerIds, $blockers, $members));

        // "New times from puzzlers I follow" switched off: no bell row, and so no push. Never asked about a member of the
        // group: their own result is no news about somebody else
        $followers = array_values(array_diff($followers, $this->getSubscribedPlayers->withFollowedTimesOff($followers)));

        $now = $this->clock->now();

        $memberRows = $this->notificationRepository->addForSolvingTime($members, NotificationType::TimeAddedWithYou, $solvingTime->id, $now);
        $this->notificationRepository->addForSolvingTime($followers, NotificationType::SubscribedPlayerAddedTime, $solvingTime->id, $now);

        // Their bell rows went in with SQL, past NotificationCreated - the phones are asked for here (docs/features/
        // mobile-apps/push-notifications.md). Two lists without a common name: nobody gets two pushes for one result
        // An online round's result goes to the profiles by itself, while the phone may still be the camera: the bell alone
        if ($memberRows !== [] && $solvingTime->createdVia !== SolvingTimeSource::OnlineRound) {
            // A hidden result being shown right now: its row goes only after the result is there (ReleaseHiddenResultHandler)
            $wasHidden = $this->hiddenResultRepository->find($solvingTime->id->toString()) !== null;
            $this->messageBus->dispatch(new PushTimeAddedWithYou($solvingTime->id, $memberRows, $wasHidden));
        }

        if ($followers !== []) {
            $this->messageBus->dispatch(new PushFollowedPlayerTime($solvingTime->id, $followers));
        }
    }
}
