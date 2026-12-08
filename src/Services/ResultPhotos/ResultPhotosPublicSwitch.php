<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultPhotos;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Entity\ResultMedia;
use SpeedPuzzling\Web\Repository\ResultMediaRepository;

/**
 * The one writer of a result's "Show to others" switch (`result_media.photos_public`, docs/features/result-photos.md
 * §3) - extracted from SetResultPhotosPublicHandler for "Show these photos to others?" of a gallery
 * (ShowResultsPhotosToOthersHandler, docs/features/galleries.md §4.1). Runs inside its caller's handler (persist only).
 *
 * - The switch is the tracker's: anybody else's value changes nothing (a teammate neither sees nor changes it).
 * - An explicit "off" is stored as a row too (only for a result with photos), unless `$offLeavesUndecided`: an "off"
 *   that only repeats how the switch opened on never-decided older photos writes nothing.
 * - A result without any photo has no row: none is written, and the row of a result whose last photo went is removed -
 *   an "on" left behind would show whatever cover the result gets later without asking.
 */
readonly final class ResultPhotosPublicSwitch
{
    public function __construct(
        private ResultMediaRepository $resultMediaRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return bool whether the switch now stands as asked (false: not the tracker, or no photo)
     */
    public function set(PuzzleSolvingTime $solvingTime, string $playerId, bool $public, bool $offLeavesUndecided = false): bool
    {
        if ($solvingTime->player === null || $solvingTime->player->id->toString() !== strtolower($playerId)) {
            return false;
        }

        $now = $this->clock->now();
        $media = $this->resultMediaRepository->ofSolvingTime($solvingTime);

        if ($solvingTime->finishedPuzzlePhoto === null) {
            // Phase 4: a row that carries a video stays (only the photos part goes)
            if ($media !== null) {
                $this->resultMediaRepository->delete($media);
            }

            return false;
        }

        if ($media !== null) {
            $media->showPhotosToOthers($public, $now);

            return true;
        }

        if ($public === false && $offLeavesUndecided) {
            return true;
        }

        $this->resultMediaRepository->save(new ResultMedia($solvingTime, $public, $now));

        return true;
    }
}
