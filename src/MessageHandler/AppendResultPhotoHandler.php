<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ResultPhoto;
use SpeedPuzzling\Web\Exceptions\CanNotModifyOtherPlayersTime;
use SpeedPuzzling\Web\Message\AppendResultPhoto;
use SpeedPuzzling\Web\Message\RecalculateBadgesForPlayer;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\ResultPhotoRepository;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosPublicSwitch;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly final class AppendResultPhotoHandler
{
    public function __construct(
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private PlayerRepository $playerRepository,
        private ResultPhotoRepository $resultPhotoRepository,
        private ResultPhotosPublicSwitch $resultPhotosPublicSwitch,
        private ClockInterface $clock,
        private MessageBusInterface $commandBus,
    ) {
    }

    public function __invoke(AppendResultPhoto $message): bool
    {
        $solvingTime = $this->puzzleSolvingTimeRepository->get($message->solvingTimeId);
        // Loaded before the lock and before the slow upload: another photo may have come meanwhile
        $this->puzzleSolvingTimeRepository->reload($solvingTime);
        $player = $this->playerRepository->get($message->playerId);

        if ($solvingTime->canBeModifiedBy($player) === false) {
            throw new CanNotModifyOtherPlayersTime();
        }

        $metadata = UploadedImageMetadata::fromArray($message->metadata);

        if ($solvingTime->finishedPuzzlePhoto === null) {
            $solvingTime->coverPhotoArranged($message->path, $metadata);

            // An import's photo is private: an "on" left from photos that are gone must not show it. Never decided stays so.
            if ($message->onlyWithoutPhoto) {
                $this->resultPhotosPublicSwitch->set($solvingTime, $message->playerId, false, offLeavesUndecided: true);
            }

            // The photographer achievements count results with a cover, like ArrangeResultPhotosHandler
            foreach ($message->achievementsLater ? [] : $solvingTime->memberPlayerIds() as $memberPlayerId) {
                $this->commandBus->dispatch(new RecalculateBadgesForPlayer($memberPlayerId));
            }

            return true;
        }

        $others = $this->resultPhotoRepository->ofSolvingTime($solvingTime);

        // Sent again after a lost answer
        if ($solvingTime->finishedPuzzlePhoto === $message->path || in_array($message->path, array_column($others, 'path'), true)) {
            return true;
        }

        if ($message->onlyWithoutPhoto || 1 + count($others) >= ResultPhoto::MAX_PHOTOS) {
            return false;
        }

        $last = $others === [] ? null : $others[array_key_last($others)];

        $this->resultPhotoRepository->save(new ResultPhoto(
            id: Uuid::uuid7(),
            puzzleSolvingTime: $solvingTime,
            path: $message->path,
            position: $last === null ? ResultPhoto::FIRST_POSITION : $last->position + 1,
            uploadMetadata: $metadata,
            createdAt: $this->clock->now(),
        ));

        return true;
    }
}
