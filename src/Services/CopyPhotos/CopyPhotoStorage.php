<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\CopyPhotos;

use ImagickException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\CopyPhotoUnreadable;
use SpeedPuzzling\Web\Results\CopyPhotos\StoredCopyPhoto;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Writes a photo of the player's own copy (docs/features/collections/home-collection/README.md "Photos of your copy")
 * as two private objects under the player's own directory (CopyPhotoLimits::directoryOf()), named by 128 random bits:
 *
 * - `<hex>.jpg` - the photo as every photo of the site is kept: at most 2000 px, its metadata stripped by
 *   ImageOptimizer::optimize() (whose summary of what the file carried is kept on the row, the browser's own reading
 *   when the file that arrived has none - UploadedImageMetadata::preferring()). Always a JPEG: these objects are shown
 *   through presigned GET URLs straight from object storage, never through the images proxy that would convert a PNG,
 *   WebP or a HEIC a browser could not shrink - so whatever is not a JPEG after optimize() is turned into one
 *   (ImageOptimizer::toJpeg()).
 * - `<hex>-thumb.jpg` - the same picture at most THUMBNAIL_SIZE px on its longer side, for the grid of the section
 *   (the square crop is the page's - object-fit).
 *
 * Nothing is written when the picture can not be read (CopyPhotoUnreadable). A failed second write deletes the first
 * object - a stray one would be pruned after a day anyway (myspeedpuzzling:prune-copy-photos).
 */
readonly final class CopyPhotoStorage
{
    public const int PHOTO_SIZE = 2000;
    public const int PHOTO_QUALITY = 85;
    public const int THUMBNAIL_SIZE = 480;
    public const int THUMBNAIL_QUALITY = 80;

    public function __construct(
        private Filesystem $filesystem,
        private ImageOptimizer $imageOptimizer,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws CopyPhotoUnreadable
     * @throws FilesystemException
     */
    public function store(string $playerId, UploadedFile $photo, null|UploadedImageMetadata $browserMetadata): StoredCopyPhoto
    {
        $file = $photo->getPathname();

        try {
            // Strips the metadata in place and answers the summary of what the file carried, read before
            $metadata = UploadedImageMetadata::preferring($this->imageOptimizer->optimize($file), $browserMetadata);
            $jpeg = self::isJpeg($file)
                ? (string) file_get_contents($file)
                : $this->imageOptimizer->toJpeg($file, self::PHOTO_SIZE, self::PHOTO_QUALITY);
            $thumbnail = $this->imageOptimizer->toJpeg($file, self::THUMBNAIL_SIZE, self::THUMBNAIL_QUALITY);
        } catch (ImagickException $exception) {
            throw new CopyPhotoUnreadable($exception);
        }

        if ($jpeg === '' || $thumbnail === '') {
            throw new CopyPhotoUnreadable();
        }

        $name = CopyPhotoLimits::directoryOf($playerId) . bin2hex(random_bytes(16));
        $path = $name . '.jpg';
        $thumbnailPath = $name . '-thumb.jpg';

        $this->filesystem->write($path, $jpeg, ['mimetype' => 'image/jpeg']);

        try {
            $this->filesystem->write($thumbnailPath, $thumbnail, ['mimetype' => 'image/jpeg']);
        } catch (FilesystemException $exception) {
            $this->delete([$path]);

            throw $exception;
        }

        return new StoredCopyPhoto($path, $thumbnailPath, $metadata);
    }

    /**
     * Best effort - what is left is pruned after a day (only objects no row references)
     *
     * @param list<string> $paths
     */
    public function delete(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                $this->filesystem->delete($path);
            } catch (FilesystemException $exception) {
                $this->logger->info('A photo of a copy that was not kept could not be deleted - the daily prune takes it', [
                    'path' => $path,
                    'exception' => $exception,
                ]);
            }
        }
    }

    private static function isJpeg(string $file): bool
    {
        return new \finfo(FILEINFO_MIME_TYPE)->file($file) === 'image/jpeg';
    }
}
