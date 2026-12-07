<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ResultPhoto;
use SpeedPuzzling\Web\Exceptions\CanNotModifyOtherPlayersTime;
use SpeedPuzzling\Web\Message\ArrangeResultPhotos;
use SpeedPuzzling\Web\Message\RecalculateBadgesForPlayer;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\ResultPhotoRepository;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/result-photos.md §3 - see ArrangeResultPhotos. Answers the paths taken off the result (list<string>).
 *
 * The invariant it keeps: a result has photos 2-5 only while it has a cover - the first photo listed is always the
 * cover, so removing the cover makes the next photo the cover. A photo's position is its place in the list (2-5).
 */
#[AsMessageHandler]
readonly final class ArrangeResultPhotosHandler
{
    public function __construct(
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private PlayerRepository $playerRepository,
        private ResultPhotoRepository $resultPhotoRepository,
        private ClockInterface $clock,
        private MessageBusInterface $commandBus,
    ) {
    }

    /**
     * @return list<string>
     */
    public function __invoke(ArrangeResultPhotos $message): array
    {
        $solvingTime = $this->puzzleSolvingTimeRepository->get($message->solvingTimeId);
        $player = $this->playerRepository->get($message->playerId);

        if ($solvingTime->canBeModifiedBy($player) === false) {
            throw new CanNotModifyOtherPlayersTime();
        }

        $photos = array_slice($message->photos, 0, ResultPhoto::MAX_PHOTOS);
        $coverBefore = $solvingTime->finishedPuzzlePhoto;
        $cover = $photos[0] ?? null;
        $removed = [];

        if ($cover === null) {
            if ($coverBefore !== null) {
                $solvingTime->coverPhotoArranged(null, null);
                $removed[] = $coverBefore;
            }
        } elseif ($cover['path'] !== $coverBefore) {
            $solvingTime->coverPhotoArranged($cover['path'], UploadedImageMetadata::fromArray($cover['metadata']));

            if ($coverBefore !== null) {
                $removed[] = $coverBefore;
            }
        }

        /** @var array<string, int> $positions path => its position (2-5) */
        $positions = [];

        foreach (array_slice($photos, 1) as $index => $photo) {
            $positions[$photo['path']] ??= ResultPhoto::FIRST_POSITION + $index;
        }

        $now = $this->clock->now();

        foreach ($this->resultPhotoRepository->ofSolvingTime($solvingTime) as $row) {
            $position = $positions[$row->path] ?? null;

            if ($position === null) {
                $this->resultPhotoRepository->delete($row);
                $removed[] = $row->path;

                continue;
            }

            if ($row->position !== $position) {
                $row->moveTo($position);
            }

            unset($positions[$row->path]);
        }

        foreach (array_slice($photos, 1) as $photo) {
            $position = $positions[$photo['path']] ?? null;

            if ($position === null) {
                continue;
            }

            $this->resultPhotoRepository->save(new ResultPhoto(
                id: Uuid::uuid7(),
                puzzleSolvingTime: $solvingTime,
                path: $photo['path'],
                position: $position,
                uploadMetadata: UploadedImageMetadata::fromArray($photo['metadata']),
                createdAt: $now,
            ));

            unset($positions[$photo['path']]);
        }

        // The photographer achievements count results with a cover (AchievementFirstMetDates)
        if (($coverBefore === null) !== ($solvingTime->finishedPuzzlePhoto === null)) {
            foreach ($solvingTime->memberPlayerIds() as $memberPlayerId) {
                $this->commandBus->dispatch(new RecalculateBadgesForPlayer($memberPlayerId));
            }
        }

        // A path still on the result (the old cover kept as photo 2, an extra made the cover) is not removed
        $kept = array_column($photos, 'path');

        return array_values(array_unique(array_diff($removed, $kept)));
    }
}
