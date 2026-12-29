<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzlePictures;

use ImagickException;
use League\Flysystem\Filesystem;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use SpeedPuzzling\Web\Services\PuzzleImageNamer;
use SpeedPuzzling\Web\Value\StoredPicture;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The files of a puzzle's pictures beside its main one (PuzzlePicture). Each gets a random name never written before: the
 * image caches keep a name for a year, and a puzzle that becomes secret later has nothing to rename (SecretPuzzleHides). A
 * replaced one stays in the storage, the puzzle's history names it (GetStoredFileReferences).
 */
readonly final class PuzzlePictureStorage
{
    public function __construct(
        private Filesystem $filesystem,
        private PuzzleImageNamer $puzzleImageNamer,
        private ImageOptimizer $imageOptimizer,
    ) {
    }

    /**
     * @throws InvalidPuzzleValues
     */
    public function storeUploaded(UploadedFile $photo): StoredPicture
    {
        $path = $this->puzzleImageNamer->secretFilename($photo->guessExtension() ?? 'jpg');

        try {
            // Makes it smaller and takes out what the file says about the phone and the place
            $this->imageOptimizer->optimize($photo->getPathname());
            $ratio = $this->imageOptimizer->getImageRatio($photo->getPathname());
        } catch (ImagickException) {
            // A damaged file that passed for a picture
            throw new InvalidPuzzleValues('The photo of the box cannot be read - use another one.');
        }

        $stream = fopen($photo->getPathname(), 'rb');
        $this->filesystem->writeStream($path, $stream);

        if (is_resource($stream)) {
            fclose($stream);
        }

        return new StoredPicture($path, $ratio);
    }

    public function copyOf(StoredPicture $picture): StoredPicture
    {
        $path = $this->puzzleImageNamer->secretFilename(pathinfo($picture->path, PATHINFO_EXTENSION) ?: 'jpg');
        $this->filesystem->copy($picture->path, $path);

        return new StoredPicture($path, $picture->ratio);
    }
}
