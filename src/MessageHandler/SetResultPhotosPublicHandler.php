<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\ResultMedia;
use SpeedPuzzling\Web\Message\SetResultPhotosPublic;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\ResultMediaRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/result-photos.md - see SetResultPhotosPublic. An explicit "off" is stored as a row too (only for a
 * result with photos): "Show all older photos" in Edit profile then leaves it off. A result without any photo gets no
 * row - its switch starts from the player's default once a photo comes.
 */
#[AsMessageHandler]
readonly final class SetResultPhotosPublicHandler
{
    public function __construct(
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private ResultMediaRepository $resultMediaRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SetResultPhotosPublic $message): void
    {
        $solvingTime = $this->puzzleSolvingTimeRepository->get($message->solvingTimeId);

        // The switch is the tracker's - a teammate editing the result neither sees nor changes it
        if ($solvingTime->player === null || $solvingTime->player->id->toString() !== strtolower($message->playerId)) {
            return;
        }

        $now = $this->clock->now();
        $media = $this->resultMediaRepository->ofSolvingTime($solvingTime);

        if ($media !== null) {
            $media->showPhotosToOthers($message->public, $now);

            return;
        }

        if ($solvingTime->finishedPuzzlePhoto === null) {
            return;
        }

        $this->resultMediaRepository->save(new ResultMedia($solvingTime, $message->public, $now));
    }
}
