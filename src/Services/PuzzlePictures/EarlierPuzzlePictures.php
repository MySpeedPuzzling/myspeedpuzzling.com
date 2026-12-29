<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzlePictures;

use League\Flysystem\Filesystem;
use SpeedPuzzling\Web\Exceptions\PuzzleImageNotRestorable;
use SpeedPuzzling\Web\Query\GetPuzzleHistory;
use SpeedPuzzling\Web\Results\EarlierPuzzlePicture;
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
        foreach ($this->getPuzzleHistory->forPuzzle($puzzleId) as $entry) {
            $path = $boxPicture ? $entry->previousBoxImage : $entry->previousImage;

            if ($entry->decisionId === null || $path === null || strtolower($entry->decisionId) !== strtolower($decisionId)) {
                continue;
            }

            if ($path === $current) {
                throw PuzzleImageNotRestorable::alreadyThePicture();
            }

            // The archive copy first (nothing renames or deletes it), else the old object itself
            foreach ([$boxPicture ? null : $entry->previousImageArchivePath, $path] as $candidate) {
                if ($candidate !== null && $this->filesystem->fileExists($candidate)) {
                    return new EarlierPuzzlePicture($entry->decisionId, new StoredPicture($candidate, $this->ratio($candidate)));
                }
            }

            throw PuzzleImageNotRestorable::pictureGone($path);
        }

        throw PuzzleImageNotRestorable::nothingToRestore();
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
