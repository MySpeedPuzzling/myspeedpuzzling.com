<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzlePictures;

use League\Flysystem\Filesystem;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleImageNotRestorable;
use SpeedPuzzling\Web\Query\GetPuzzleHistory;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\EarlierPictures;
use SpeedPuzzling\Web\Results\EarlierPuzzlePicture;
use SpeedPuzzling\Web\Results\PuzzleHistoryEntry;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use SpeedPuzzling\Web\Value\StoredPicture;
use Throwable;

/**
 * A puzzle's earlier picture as its history shows it (GetPuzzleHistory), for "Restore this picture" and "Use as the box
 * picture". Copied from its originals archive copy when the approval kept one, else from the old object itself.
 */
readonly final class EarlierPuzzlePictures
{
    public function __construct(
        private GetPuzzleHistory $getPuzzleHistory,
        private Filesystem $filesystem,
        private ImageOptimizer $imageOptimizer,
        private PlayerRepository $playerRepository,
    ) {
    }

    /**
     * @param bool $boxPicture The box picture the line replaced, not the main one
     * @param null|string $current The picture the puzzle has in that place now
     *
     * @throws PuzzleImageNotRestorable
     */
    public function get(string $puzzleId, string $decisionId, bool $boxPicture, null|string $current): EarlierPuzzlePicture
    {
        $entry = $this->line($puzzleId, $decisionId);

        if (($boxPicture ? $entry->previousBoxImage : $entry->previousImage) === $current && $current !== null) {
            throw PuzzleImageNotRestorable::alreadyThePicture();
        }

        return $this->stored($entry, $boxPicture);
    }

    /**
     * Both pictures as they were before the line, which left the ones the puzzle has now.
     *
     * @throws PuzzleImageNotRestorable
     */
    public function both(string $puzzleId, string $decisionId, null|string $mainNow, null|string $boxNow): EarlierPictures
    {
        $entry = $this->line($puzzleId, $decisionId);

        if ($entry->leftBothPictures($mainNow, $boxNow) === false) {
            throw PuzzleImageNotRestorable::changedSince();
        }

        return new EarlierPictures(
            main: $this->stored($entry, boxPicture: false),
            box: $entry->previousBoxImage !== null ? $this->stored($entry, boxPicture: true) : null,
        );
    }

    /**
     * Whose photo a box picture is that comes back: still its uploader's, nobody's once that account is deleted. The
     * moderator's when the line does not say, or when it was the main picture.
     */
    public function uploader(EarlierPuzzlePicture $picture, Player $moderator): null|Player
    {
        if ($picture->addedById === null) {
            return $moderator;
        }

        try {
            return $this->playerRepository->get($picture->addedById);
        } catch (PlayerNotFound) {
            return null;
        }
    }

    private function line(string $puzzleId, string $decisionId): PuzzleHistoryEntry
    {
        foreach ($this->getPuzzleHistory->forPuzzle($puzzleId) as $entry) {
            if ($entry->decisionId !== null && strtolower($entry->decisionId) === strtolower($decisionId)) {
                return $entry;
            }
        }

        throw PuzzleImageNotRestorable::nothingToRestore();
    }

    private function stored(PuzzleHistoryEntry $entry, bool $boxPicture): EarlierPuzzlePicture
    {
        $path = $boxPicture ? $entry->previousBoxImage : $entry->previousImage;

        if ($path === null || $entry->decisionId === null) {
            throw PuzzleImageNotRestorable::nothingToRestore();
        }

        // The archive copy first (nothing renames or deletes it), else the old object itself
        foreach ([$boxPicture ? null : $entry->previousImageArchivePath, $path] as $candidate) {
            if ($candidate !== null && $this->filesystem->fileExists($candidate)) {
                return new EarlierPuzzlePicture(
                    $entry->decisionId,
                    new StoredPicture($candidate, $this->ratio($candidate)),
                    $boxPicture ? $entry->previousBoxAddedById : null,
                );
            }
        }

        throw PuzzleImageNotRestorable::pictureGone($path);
    }

    /**
     * Width / height of the stored picture - null when it cannot be read; the page then shows it without a known ratio.
     */
    private function ratio(string $storedImage): null|float
    {
        try {
            return $this->imageOptimizer->getImageRatioFromBlob($this->filesystem->read($storedImage));
        } catch (Throwable) {
            return null;
        }
    }
}
