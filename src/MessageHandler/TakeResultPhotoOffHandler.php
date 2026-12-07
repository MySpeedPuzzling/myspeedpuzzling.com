<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ModerationAction;
use SpeedPuzzling\Web\Entity\ResultPhoto;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Message\RecalculateBadgesForPlayer;
use SpeedPuzzling\Web\Message\TakeResultPhotoOff;
use SpeedPuzzling\Web\Repository\ModerationActionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\ResultMediaRepository;
use SpeedPuzzling\Web\Repository\ResultPhotoRepository;
use SpeedPuzzling\Web\Value\ModerationActionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/result-photos.md §5 - see TakeResultPhotoOff. Keeps ArrangeResultPhotosHandler's invariant: photos 2-5
 * only while there is a cover, positions 2.. without gaps.
 */
#[AsMessageHandler]
readonly final class TakeResultPhotoOffHandler
{
    public function __construct(
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private PlayerRepository $playerRepository,
        private ResultPhotoRepository $resultPhotoRepository,
        private ModerationActionRepository $moderationActionRepository,
        private ClockInterface $clock,
        private MessageBusInterface $commandBus,
        private ResultMediaRepository $resultMediaRepository,
    ) {
    }

    /**
     * @return list<string> the paths taken off the result
     * @throws PuzzleSolvingTimeNotFound
     * @throws PlayerNotFound
     */
    public function __invoke(TakeResultPhotoOff $message): array
    {
        $solvingTime = $this->puzzleSolvingTimeRepository->get($message->solvingTimeId);
        $admin = $this->playerRepository->get($message->adminId);

        if ($solvingTime->finishedPuzzlePhoto === null) {
            return [];
        }

        $others = $this->resultPhotoRepository->ofSolvingTime($solvingTime);

        if ($solvingTime->finishedPuzzlePhoto === $message->path) {
            $next = array_shift($others);
            $solvingTime->coverPhotoRemovedByModerators($next?->path, $next?->uploadMetadata());

            if ($next !== null) {
                $this->resultPhotoRepository->delete($next);
            }
        } else {
            $taken = null;

            foreach ($others as $index => $photo) {
                if ($photo->path === $message->path) {
                    $taken = $photo;
                    unset($others[$index]);
                }
            }

            if ($taken === null) {
                return [];
            }

            $this->resultPhotoRepository->delete($taken);
        }

        foreach (array_values($others) as $index => $photo) {
            if ($photo->position !== ResultPhoto::FIRST_POSITION + $index) {
                $photo->moveTo(ResultPhoto::FIRST_POSITION + $index);
            }
        }

        $this->moderationActionRepository->save(new ModerationAction(
            id: Uuid::uuid7(),
            targetPlayer: $solvingTime->player,
            admin: $admin,
            actionType: ModerationActionType::ResultPhotoRemoved,
            performedAt: $this->clock->now(),
            reason: trim(sprintf('Result %s, photo %s. %s', $solvingTime->id->toString(), $message->path, $message->reason ?? '')),
        ));

        // The photographer achievements count results with a cover (AchievementFirstMetDates)
        if ($solvingTime->finishedPuzzlePhoto === null) {
            // No photo, no "Show to others" (SetResultPhotosPublicHandler): a cover that comes later is decided again
            $media = $this->resultMediaRepository->ofSolvingTime($solvingTime);

            if ($media !== null) {
                $this->resultMediaRepository->delete($media);
            }

            foreach ($solvingTime->memberPlayerIds() as $memberPlayerId) {
                $this->commandBus->dispatch(new RecalculateBadgesForPlayer($memberPlayerId));
            }
        }

        return [$message->path];
    }
}
