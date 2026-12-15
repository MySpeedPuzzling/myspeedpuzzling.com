<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Card;

use DateTimeImmutable;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToRetrieveMetadata;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\KeptResultImage;
use SpeedPuzzling\Web\Value\CardKind;

/**
 * Preview cards of galleries and event photos (docs/features/galleries.md §5.3), kept on local disk for KEEP_HOURS
 * like the result share images (ResultImageCache) - on the same disk (`app.storage.result_images`, a volume shared by
 * every container in production), in a directory of their own: `cards/<kind>/<id>/<version>.jpg`. The hourly
 * `myspeedpuzzling:prune-result-images` prunes it too. Safe to keep: a card never depends on who looks.
 *
 * Losing a card costs a redraw, so a failure here never fails the image: it is logged at warning and the card is drawn
 * anyway.
 */
readonly final class CardCache
{
    public const int KEEP_HOURS = 48;
    public const string DIRECTORY = 'cards';

    public function __construct(
        private Filesystem $filesystem,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param string $subjectId the gallery's, the event's or the player's id - never a share token, which must not sit in a file name
     * @param string $extension the image format: `jpg`, `png` or `webp` (the Puzzled colour mosaic, transparent)
     * @throws \InvalidArgumentException not an id, not a version or not an image extension
     */
    public static function pathOf(CardKind $kind, string $subjectId, string $version, string $extension = 'jpg'): string
    {
        if (Uuid::isValid($subjectId) === false || CardVersion::looksValid($version) === false || in_array($extension, ['jpg', 'png', 'webp'], true) === false) {
            throw new \InvalidArgumentException('A card is kept under an id and a version.');
        }

        return sprintf('%s/%s/%s/%s.%s', self::DIRECTORY, $kind->value, strtolower($subjectId), $version, $extension);
    }

    /**
     * @param int $keepSeconds how old the card may be - shorter for one that should soon be drawn again
     */
    public function read(string $path, int $keepSeconds = self::KEEP_HOURS * 3600): null|KeptResultImage
    {
        try {
            try {
                $lastModified = $this->filesystem->lastModified($path);
            } catch (UnableToRetrieveMetadata $exception) {
                // Not kept (yet) is the normal case
                if ($this->filesystem->fileExists($path) === false) {
                    return null;
                }

                throw $exception;
            }

            if ($lastModified < $this->clock->now()->getTimestamp() - $keepSeconds) {
                return null;
            }

            return new KeptResultImage(
                $this->filesystem->read($path),
                $this->clock->now()->setTimestamp($lastModified),
            );
        } catch (FilesystemException $exception) {
            $this->logger->warning('Could not read a kept card', [
                'path' => $path,
                'exception' => $exception,
            ]);

            return null;
        }
    }

    /**
     * How much longer a card drawn at that moment is served as it is
     */
    public function secondsKeptAfter(DateTimeImmutable $drawnAt): int
    {
        return max(0, $drawnAt->getTimestamp() - $this->oldestKept());
    }

    public function write(string $path, string $content): void
    {
        // Written aside and renamed into place, so a request reading the card at the same moment never gets half of it
        $temporaryPath = sprintf('%s.%s.tmp', $path, bin2hex(random_bytes(4)));

        try {
            $this->filesystem->write($temporaryPath, $content);
            $this->filesystem->move($temporaryPath, $path);
        } catch (FilesystemException $exception) {
            $this->logger->warning('Could not keep a card', [
                'path' => $path,
                'exception' => $exception,
            ]);
        }
    }

    /**
     * Deletes the cards older than KEEP_HOURS (and leftovers of an interrupted write), then the directories of
     * galleries and events left without any card
     *
     * @return int cards deleted
     */
    public function prune(): int
    {
        $oldestKept = $this->oldestKept();
        $deleted = 0;
        /** @var array<string, bool> $directoryKeepsSomething */
        $directoryKeepsSomething = [];

        try {
            /** @var StorageAttributes $item */
            foreach ($this->filesystem->listContents(self::DIRECTORY, true) as $item) {
                if ($item->isFile() === false) {
                    continue;
                }

                // cards/<kind>/<id>
                $subjectDirectory = implode('/', array_slice(explode('/', $item->path()), 0, 3));
                $directoryKeepsSomething[$subjectDirectory] ??= false;

                if (($item->lastModified() ?? 0) >= $oldestKept) {
                    $directoryKeepsSomething[$subjectDirectory] = true;

                    continue;
                }

                $this->filesystem->delete($item->path());
                $deleted++;
            }

            foreach ($directoryKeepsSomething as $directory => $keepsSomething) {
                if ($keepsSomething === false) {
                    $this->filesystem->deleteDirectory($directory);
                }
            }
        } catch (FilesystemException $exception) {
            $this->logger->warning('Could not prune kept cards', [
                'exception' => $exception,
            ]);
        }

        return $deleted;
    }

    private function oldestKept(): int
    {
        return $this->clock->now()->getTimestamp() - self::KEEP_HOURS * 3600;
    }
}
