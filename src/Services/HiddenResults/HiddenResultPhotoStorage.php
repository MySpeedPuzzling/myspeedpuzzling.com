<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HiddenResults;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Value\HiddenResultLimits;
use SpeedPuzzling\Web\Value\HiddenResultPhoto;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The photos of a hidden result wait in their owner's private storage (`private/hidden-results/<player>/<id>/<n>`,
 * never served - the images host denies `/private/`) exactly as they arrived: the release hands them to the normal
 * add message and StoreResultPhotos, which strip and store them like any photo of the form.
 *
 * Temporary files of a release are removed by reset() (worker mode) or forget().
 */
final class HiddenResultPhotoStorage implements ResetInterface
{
    /** @var list<string> */
    private array $temporaryFiles = [];

    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws FilesystemException
     */
    public function keep(UploadedFile $file, string $playerId, string $hiddenResultId, int $index, null|UploadedImageMetadata $browserMetadata): HiddenResultPhoto
    {
        $path = HiddenResultLimits::objectKey($playerId, $hiddenResultId, $index);
        $stream = fopen($file->getPathname(), 'rb');

        if ($stream === false) {
            throw new \RuntimeException('A photo of a hidden result could not be read.');
        }

        try {
            $this->filesystem->writeStream($path, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $name = $file->getClientOriginalName() !== '' ? $file->getClientOriginalName() : 'photo.jpg';

        return new HiddenResultPhoto($path, $name, $file->getMimeType() ?? 'image/jpeg', $browserMetadata);
    }

    /**
     * The kept photo as a file the add message takes - null when it is gone (told as a warning: a person should look).
     */
    public function restore(HiddenResultPhoto $photo): null|UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'hidden-result-');

        if ($path === false) {
            return null;
        }

        $this->temporaryFiles[] = $path;

        try {
            $source = $this->filesystem->readStream($photo->path);
            $target = fopen($path, 'wb');

            if ($target === false) {
                return null;
            }

            stream_copy_to_stream($source, $target);
            fclose($target);

            if (is_resource($source)) {
                fclose($source);
            }
        } catch (FilesystemException $e) {
            $this->logger->warning('A photo of a hidden result could not be read back', [
                'path' => $photo->path,
                'exception' => $e,
            ]);

            return null;
        }

        return new UploadedFile($path, $photo->name, $photo->mime, UPLOAD_ERR_OK, test: true);
    }

    /**
     * Best effort - a photo left behind is removed with the player's directory at account deletion.
     *
     * @param list<string> $paths
     */
    public function delete(array $paths): void
    {
        foreach ($paths as $path) {
            if (str_starts_with($path, HiddenResultLimits::STORAGE_PREFIX) === false) {
                continue;
            }

            try {
                $this->filesystem->delete($path);
            } catch (FilesystemException $e) {
                $this->logger->info('A photo of a hidden result could not be deleted', [
                    'path' => $path,
                    'exception' => $e,
                ]);
            }
        }
    }

    public function forget(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        $this->temporaryFiles = [];
    }

    public function reset(): void
    {
        $this->forget();
    }
}
