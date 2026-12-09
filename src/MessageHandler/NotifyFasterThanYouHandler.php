<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Message\NotifyFasterThanYou;
use SpeedPuzzling\Web\Query\GetOvertakenPlayers;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\SuspiciousTimeCaseRepository;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsFeature;
use SpeedPuzzling\Web\Services\SuspiciousTimes\SingleTimeSuspicionCheck;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PuzzlingType;
use SpeedPuzzling\Web\Value\SolveMoment;
use SpeedPuzzling\Web\Value\SuspiciousTimeCaseStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Someone was faster than you", an hour after the finish (docs/features/home-feed/phase-3-reactions-share.md
 * D-faster-delay). Everything is checked again on the LIVE row: it still exists with the time and puzzle it was
 * finished with, it does not need verification, no pending verification case waits on it, the scan's own classifier
 * does not raise it (SingleTimeSuspicionCheck - it fails open) - and the finisher is still public and not opted out
 * (GetOvertakenPlayers). The receivers, their bests and the caps are computed now too. Anything else: nothing is sent.
 * At most MAX_RECEIVERS per finish - followers of the finisher first, then the nearest best (D-q5).
 */
#[AsMessageHandler]
readonly final class NotifyFasterThanYouHandler
{
    public const int MAX_RECEIVERS = 10;
    public const int DELAY_MINUTES = 60;

    public function __construct(
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private SuspiciousTimeCaseRepository $suspiciousTimeCaseRepository,
        private SingleTimeSuspicionCheck $singleTimeSuspicionCheck,
        private GetOvertakenPlayers $getOvertakenPlayers,
        private PlayerRepository $playerRepository,
        private NotificationRepository $notificationRepository,
        private ReactionsFeature $reactionsFeature,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(NotifyFasterThanYou $message): void
    {
        try {
            $time = $this->puzzleSolvingTimeRepository->get($message->solvingTimeId);
        } catch (PuzzleSolvingTimeNotFound) {
            return;
        }

        $finisher = $time->player;

        if (
            $finisher === null
            || $time->secondsToSolve !== $message->seconds
            || $time->puzzle->id->toString() !== strtolower($message->puzzleId)
            || $time->suspicious
            || $time->puzzlingType !== PuzzlingType::Solo
        ) {
            return;
        }

        $case = $this->suspiciousTimeCaseRepository->findByTime($message->solvingTimeId);

        if ($case !== null && $case->status === SuspiciousTimeCaseStatus::Pending) {
            return;
        }

        $assessment = $this->singleTimeSuspicionCheck->forEntry(
            playerId: $finisher->id->toString(),
            puzzleId: $message->puzzleId,
            seconds: $message->seconds,
            puzzlingType: PuzzlingType::Solo,
            puzzlersCount: 1,
            excludeTimeId: $message->solvingTimeId,
            moment: SolveMoment::of($time->finishedAt, $time->trackedAt),
            withOtherEditions: false,
        );

        if ($assessment !== null && $assessment->isRaised()) {
            return;
        }

        $receivers = $this->getOvertakenPlayers->byFinish($message->solvingTimeId, self::MAX_RECEIVERS, $this->reactionsFeature->isOn());
        $now = $this->clock->now();

        foreach ($receivers as $receiver) {
            $this->notificationRepository->save(new Notification(
                id: Uuid::uuid7(),
                player: $this->playerRepository->get($receiver->playerId),
                type: NotificationType::FasterThanYou,
                notifiedAt: $now,
                targetSolvingTime: $time,
                actorPlayer: $finisher,
            ));
        }
    }
}
