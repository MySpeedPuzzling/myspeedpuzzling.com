<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\UnofficialResults;

use ImagickException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\UnofficialResultRefused;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStores;
use SpeedPuzzling\Web\Services\OnlineRounds\S3QueryPresigner;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use SpeedPuzzling\Web\Value\UnofficialResultRefusal;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The photo an absent puzzler may send with their time (docs/features/online-competitions/venue-parts.md §5 "Steps") -
 * for the hosts only: a private object `private/unofficial-results/<roundId>/<hex>.jpg` (the images host never serves
 * `private/`), at most 2000 px, its metadata stripped (ImageOptimizer), always a JPEG. Shown on the results desk through
 * presigned GET links of URL_SECONDS (the desk is `private, no-store`), never on a public page.
 */
readonly final class UnofficialResultPhotos
{
    public const string DIRECTORY = 'private/unofficial-results/';
    public const int PHOTO_SIZE = 2000;
    public const int PHOTO_QUALITY = 85;
    public const int URL_SECONDS = 900;
    // A phone's photo is a few MB; anything far above it is not a photo of a puzzle
    public const int MAX_BYTES = 25 * 1024 * 1024;

    public function __construct(
        private Filesystem $filesystem,
        private ImageOptimizer $imageOptimizer,
        private S3QueryPresigner $presigner,
        private OnlineMediaStores $stores,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws UnofficialResultRefused the picture can not be read - nothing was written
     * @throws FilesystemException
     */
    public function store(string $roundId, UploadedFile $photo): string
    {
        $file = $photo->getPathname();

        if ($photo->getSize() > self::MAX_BYTES) {
            throw new UnofficialResultRefused(UnofficialResultRefusal::PhotoUnreadable);
        }

        try {
            $this->imageOptimizer->optimize($file);
            $jpeg = $this->imageOptimizer->toJpeg($file, self::PHOTO_SIZE, self::PHOTO_QUALITY);
        } catch (ImagickException) {
            throw new UnofficialResultRefused(UnofficialResultRefusal::PhotoUnreadable);
        }

        if ($jpeg === '') {
            throw new UnofficialResultRefused(UnofficialResultRefusal::PhotoUnreadable);
        }

        $path = self::DIRECTORY . strtolower($roundId) . '/' . bin2hex(random_bytes(16)) . '.jpg';
        $this->filesystem->write($path, $jpeg, ['mimetype' => 'image/jpeg']);

        return $path;
    }

    /**
     * A short-lived link for a host's eyes - the caller checked that the viewer may manage the round
     */
    public function hostUrl(string $path): string
    {
        return $this->presigner->presign(
            $this->stores->publicLocation(OnlineMediaStore::Primary),
            'GET',
            $path,
            [],
            $this->clock->now(),
            self::URL_SECONDS,
        );
    }

    /**
     * Best effort - an object that stays is unreferenced and harmless
     *
     * @param list<string> $paths
     */
    public function delete(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                $this->filesystem->delete($path);
            } catch (FilesystemException $exception) {
                $this->logger->info('A photo of an unofficial result could not be deleted', [
                    'path' => $path,
                    'exception' => $exception,
                ]);
            }
        }
    }
}
