<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Imagick;
use ImagickException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\OnlineStageRefused;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStores;
use SpeedPuzzling\Web\Services\OnlineRounds\S3QueryPresigner;
use SpeedPuzzling\Web\Value\FinishedPuzzlePhoto;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use SpeedPuzzling\Web\Value\StageRefusal;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The pictures of an event's slides (docs/features/online-competitions/venue-parts.md §3 "Showing something to
 * everybody"): JPEG, PNG, WebP (any picture the site takes - FinishedPuzzlePhoto: no SVG, no PDF), at most MAX_BYTES each
 * and MAX_PIXELS by the file's header (Imagick::pingImage() decodes no pixel - a decompression bomb is refused before
 * anything is decoded). Each is converted to a plain JPEG of at most SLIDE_SIZE px without metadata (ImageOptimizer) and
 * kept private: `private/online-slides/<competitionId>/<hex>.jpg` (the images host never serves `private/`). A page sees
 * a slide only through a presigned GET link of URL_SECONDS - a puzzler's page only the one on air (OnlineStageView).
 *
 * Decoding happens outside any transaction and lock (AddOnlineSlidesHandler), the row is written afterwards under
 * StageLock (RecordOnlineSlides). Files go with their rows 30 days after the event (PruneOnlineSlides), which also sweeps
 * a file no row holds (a process that died between the two steps).
 */
readonly final class OnlineSlideFiles
{
    public const string DIRECTORY = 'private/online-slides/';
    public const int MAX_BYTES = 10_000_000;
    // A 8K screenshot is 33 Mpx; above this it is no slide but a decompression bomb
    public const int MAX_PIXELS = 60_000_000;
    public const int SLIDE_SIZE = 1920;
    public const int SLIDE_QUALITY = 88;
    // "a signed address that lives for minutes" (§3 "Secrets")
    public const int URL_SECONDS = 300;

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
     * Checked by the page before anything is dispatched, and again by store()
     */
    public function refusalOf(UploadedFile $file): null|StageRefusal
    {
        if ($file->isValid() === false || $file->getSize() > self::MAX_BYTES) {
            return StageRefusal::SlideUnreadable;
        }

        if (count($this->validator->validate($file, FinishedPuzzlePhoto::constraint())) > 0) {
            return StageRefusal::SlideUnreadable;
        }

        $pixels = $this->pixelsOf($file->getPathname());

        if ($pixels === null || $pixels <= 0) {
            return StageRefusal::SlideUnreadable;
        }

        return $pixels > self::MAX_PIXELS ? StageRefusal::SlideTooManyPixels : null;
    }

    /**
     * Converts and writes one slide - outside any transaction and lock
     *
     * @return array{path: string, bytes: int, width: int, height: int}
     * @throws OnlineStageRefused the picture can not be read - nothing was written
     * @throws FilesystemException
     */
    public function store(string $competitionId, UploadedFile $file): array
    {
        $refusal = Uuid::isValid($competitionId) ? $this->refusalOf($file) : StageRefusal::SlideUnreadable;

        if ($refusal !== null) {
            throw new OnlineStageRefused($refusal);
        }

        try {
            $jpeg = $this->imageOptimizer->toJpeg($file->getPathname(), self::SLIDE_SIZE, self::SLIDE_QUALITY);
        } catch (ImagickException) {
            throw new OnlineStageRefused(StageRefusal::SlideUnreadable);
        }

        $size = $jpeg === '' ? false : getimagesizefromstring($jpeg);

        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw new OnlineStageRefused(StageRefusal::SlideUnreadable);
        }

        $path = self::DIRECTORY . strtolower($competitionId) . '/' . bin2hex(random_bytes(16)) . '.jpg';
        $this->filesystem->write($path, $jpeg, ['mimetype' => 'image/jpeg']);

        return ['path' => $path, 'bytes' => strlen($jpeg), 'width' => $size[0], 'height' => $size[1]];
    }

    /**
     * A link of URL_SECONDS - the caller decided the viewer may see this slide now
     */
    public function url(string $path): string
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
     * Best effort - a file that stays is unreferenced and harmless, PruneOnlineSlides sweeps it
     *
     * @param list<string> $paths
     */
    public function delete(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                $this->filesystem->delete($path);
            } catch (FilesystemException $exception) {
                $this->logger->info('A slide could not be deleted', ['path' => $path, 'exception' => $exception]);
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
