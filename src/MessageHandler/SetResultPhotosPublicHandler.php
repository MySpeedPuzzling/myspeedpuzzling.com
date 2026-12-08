<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\SetResultPhotosPublic;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosPublicSwitch;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/result-photos.md - see SetResultPhotosPublic. The rules of the switch (only the tracker's value counts,
 * an explicit "off" is stored, an "off" that only repeats how the switch opened on never-decided older photos writes
 * nothing, a result without any photo keeps no row) are ResultPhotosPublicSwitch's - the one writer of the switch,
 * shared with "Show these photos to others?" of a gallery (docs/features/galleries.md §4.1).
 */
#[AsMessageHandler]
readonly final class SetResultPhotosPublicHandler
{
    public function __construct(
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private ResultPhotosPublicSwitch $resultPhotosPublicSwitch,
    ) {
    }

    public function __invoke(SetResultPhotosPublic $message): void
    {
        $solvingTime = $this->puzzleSolvingTimeRepository->get($message->solvingTimeId);

        $this->resultPhotosPublicSwitch->set($solvingTime, $message->playerId, $message->public, $message->offLeavesUndecided);
    }
}
