<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\EventPhotosNotManageable;
use SpeedPuzzling\Web\Message\ReorderOfficialEventPhotos;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\EventPhotoRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosManagement;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The team arranges its Official photos (docs/features/galleries.md §4.2) under the event's lock. The tab is paged, so
 * an arrangement names the photos of one page: they swap among the places they held (the n-th place of those photos
 * goes to the n-th id of `$order`), every other photo keeps its place, then the whole tab is numbered 1..n. Unknown or
 * repeated ids are ignored; a photo the list leaves out keeps its place.
 */
#[AsMessageHandler]
readonly final class ReorderOfficialEventPhotosHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private PlayerRepository $playerRepository,
        private EventPhotoRepository $eventPhotoRepository,
        private EventPhotosManagement $eventPhotosManagement,
    ) {
    }

    /**
     * @throws EventPhotosNotManageable
     */
    public function __invoke(ReorderOfficialEventPhotos $message): void
    {
        $competition = $this->competitionRepository->get($message->competitionId);
        $this->eventPhotosManagement->assertManages($this->playerRepository->get($message->playerId), $competition);

        $photos = $this->eventPhotoRepository->officialOf($message->competitionId);
        $byId = [];

        foreach ($photos as $index => $photo) {
            $byId[strtolower($photo->id->toString())] = $index;
        }

        // The listed photos' indexes in the current order (their places), and the same photos in the new order
        $moved = [];

        foreach ($message->order as $photoId) {
            $key = strtolower($photoId);

            if (isset($byId[$key]) && in_array($byId[$key], $moved, true) === false) {
                $moved[] = $byId[$key];
            }
        }

        if ($moved === []) {
            return;
        }

        $places = $moved;
        sort($places);
        $arranged = $photos;

        foreach ($places as $n => $place) {
            $arranged[$place] = $photos[$moved[$n]];
        }

        foreach (array_values($arranged) as $index => $photo) {
            if ($photo->sort !== $index + 1) {
                $photo->moveTo($index + 1);
            }
        }
    }
}
