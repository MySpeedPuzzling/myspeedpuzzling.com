<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleBoxes;

use League\Flysystem\Filesystem;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use SpeedPuzzling\Web\Services\PuzzleImageNamer;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The file of a box's picture, always one of its own under a name never written before (the image caches keep a name for a
 * year). An earlier one stays in the storage: the decision log names it, like a puzzle's earlier pictures.
 */
readonly final class PuzzleBoxPictures
{
    public function __construct(
        private Filesystem $filesystem,
        private PuzzleImageNamer $puzzleImageNamer,
        private ImageOptimizer $imageOptimizer,
    ) {
    }

    /**
     * @throws InvalidPuzzleBox
     */
    public function storeUploaded(UploadedFile $photo): string
    {
        $path = $this->puzzleImageNamer->secretFilename($photo->guessExtension() ?? 'jpg');

        try {
            $this->imageOptimizer->optimize($photo->getPathname());
        } catch (\ImagickException) {
            // A damaged file that passed for a picture
            throw new InvalidPuzzleBox('That photo cannot be read - use another one.');
        }

        $stream = fopen($photo->getPathname(), 'rb');
        $this->filesystem->writeStream($path, $stream);

        if (is_resource($stream)) {
            fclose($stream);
        }

        return $path;
    }

    /**
     * A copy: the puzzle keeps its picture, and a proposal its photo until it is decided.
     */
    public function copyOf(string $storedImage): string
    {
        $path = $this->puzzleImageNamer->secretFilename(pathinfo($storedImage, PATHINFO_EXTENSION) ?: 'jpg');
        $this->filesystem->copy($storedImage, $path);

        return $path;
    }
}
