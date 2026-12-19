<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\UnofficialResults;

use Imagick;
use ImagickException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\UnofficialResultRefused;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStores;
use SpeedPuzzling\Web\Services\OnlineRounds\S3QueryPresigner;
use SpeedPuzzling\Web\Value\FinishedPuzzlePhoto;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use SpeedPuzzling\Web\Value\UnofficialResultRefusal;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The photo an absent puzzler may send with their time (docs/features/online-competitions/venue-parts.md §5 "Steps") -
 * for the hosts only: a private object `private/unofficial-results/<roundId>/<hex>.jpg` (the images host never serves
 * `private/`), at most 2000 px, its metadata stripped (ImageOptimizer), always a JPEG. Shown on the results desk through
 * presigned GET links of URL_SECONDS (the desk is `private, no-store`), never on a public page. A refused row lets go of
 * its photo; rows and photos go 90 days after the round's window closed (PruneUnofficialResults).
 */
readonly final class UnofficialResultPhotos
{
    public const string DIRECTORY = 'private/unofficial-results/';
    public const int PHOTO_SIZE = 2000;
    public const int PHOTO_QUALITY = 85;
    public const int URL_SECONDS = 900;
    // The largest phone photos are 200 MP (16320 x 12240): above that it is no photo of a puzzle but a decompression bomb
    public const int MAX_PIXELS = 210_000_000;

    public function __construct(
        private Filesystem $filesystem,
        private ImageOptimizer $imageOptimizer,
        private ValidatorInterface $validator,
        private S3QueryPresigner $presigner,
        private OnlineMediaStores $stores,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Whether the upload may be converted at all - checked by the page before anything is dispatched, and again by
     * store(): what every photo of the site must be (FinishedPuzzlePhoto: an image of PhotoUploadLimits' types and size -
     * no SVG, no PDF), and at most MAX_PIXELS, read from the file's header (Imagick::pingImage() decodes no pixel)
     */
    public function isAcceptable(UploadedFile $photo): bool
    {
        if ($photo->isValid() === false || count($this->validator->validate($photo, FinishedPuzzlePhoto::constraint())) > 0) {
            return false;
        }

        $pixels = $this->pixelsOf($photo->getPathname());

        return $pixels !== null && $pixels > 0 && $pixels <= self::MAX_PIXELS;
    }

    /**
     * Converts the photo to a plain JPEG (ImageOptimizer::toJpeg(): the first frame, oriented, at most PHOTO_SIZE px, no
     * metadata but the colour profile) and writes it - outside any transaction and lock (SendUnofficialResultHandler)
     *
     * @throws UnofficialResultRefused the picture can not be read - nothing was written
     * @throws FilesystemException
     */
    public function store(string $roundId, UploadedFile $photo): string
    {
        if (Uuid::isValid($roundId) === false || $this->isAcceptable($photo) === false) {
            throw new UnofficialResultRefused(UnofficialResultRefusal::PhotoUnreadable);
        }

        try {
            $jpeg = $this->imageOptimizer->toJpeg($photo->getPathname(), self::PHOTO_SIZE, self::PHOTO_QUALITY);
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
     * Best effort - an object that stays is unreferenced and harmless, and the daily PruneUnofficialResults sweeps it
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

    private function pixelsOf(string $file): null|int
    {
        $imagick = new Imagick();

        try {
            $imagick->pingImage($file);

            return $imagick->getImageWidth() * $imagick->getImageHeight();
        } catch (ImagickException) {
            return null;
        } finally {
            $imagick->clear();
            $imagick->destroy();
        }
    }
}
