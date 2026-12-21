<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Message\TellAboutSharedResults;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class TellAboutSharedResultsHandler
{
    public function __construct(
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private PlayerRepository $playerRepository,
        private NotificationRepository $notificationRepository,
        private GetUserBlocks $getUserBlocks,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(TellAboutSharedResults $message): void
    {
        $solvingTime = $this->puzzleSolvingTimeRepository->get($message->timeId);
        $player = $this->playerRepository->get($message->playerId);
        $team = $solvingTime->puzzlingTeam;

        if ($team === null) {
            return;
        }

        $blockerIds = $this->getUserBlocks->blockersOf([$player->id->toString()]);

        foreach ($solvingTime->memberPlayerIds() as $memberId) {
            if ($memberId === $player->id->toString() || in_array($memberId, $blockerIds, true)) {
                continue;
            }

            $member = $this->playerRepository->get($memberId);

            // Page after page of a long list is one piece of news
            if ($this->notificationRepository->hasUnreadTeamNotification($member, $team, $player, NotificationType::ResultsSharedWithYou)) {
                continue;
            }

            $this->notificationRepository->save(new Notification(
                Uuid::uuid7(),
                $member,
                NotificationType::ResultsSharedWithYou,
                $this->clock->now(),
                actorPlayer: $player,
                targetPuzzlingTeam: $team,
            ));
        }
    }
}
