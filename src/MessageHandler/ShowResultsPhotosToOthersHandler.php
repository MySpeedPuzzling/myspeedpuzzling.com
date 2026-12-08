<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Message\ShowResultsPhotosToOthers;
use SpeedPuzzling\Web\Query\GetGalleryShareReadiness;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosPublicSwitch;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/galleries.md §4.1 `ShowResultsPhotosToOthers`: the album's finishes the owner tracked with "Show to
 * others" off (GalleryShareReadiness group a - read once, here), switched on one by one through
 * ResultPhotosPublicSwitch, the one writer of the switch (which checks the tracker again). At most
 * GalleryLimits::MAX_ITEMS results - an album holds no more.
 *
 * The switch is per result, so it shows them everywhere (the profile, the puzzles' pages, events' photos) - the prompt
 * says so before the owner taps.
 */
#[AsMessageHandler]
readonly final class ShowResultsPhotosToOthersHandler
{
    public function __construct(
        private GalleryRepository $galleryRepository,
        private GetGalleryShareReadiness $getGalleryShareReadiness,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private ResultPhotosPublicSwitch $resultPhotosPublicSwitch,
    ) {
    }

    /**
     * @return int how many finishes now show their photos to others
     * @throws GalleryNotFound also for somebody else's gallery and the photo wall
     */
    public function __invoke(ShowResultsPhotosToOthers $message): int
    {
        $gallery = $this->galleryRepository->getAlbumOwnedBy($message->galleryId, $message->playerId);
        $readiness = $this->getGalleryShareReadiness->of($gallery->id->toString(), $message->playerId);
        $switched = 0;

        foreach ($readiness->switchableResultIds as $resultId) {
            $solvingTime = $this->puzzleSolvingTimeRepository->get($resultId);

            if ($this->resultPhotosPublicSwitch->set($solvingTime, $message->playerId, true)) {
                $switched++;
            }
        }

        return $switched;
    }
}
