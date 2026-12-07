<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use League\Flysystem\Filesystem;
use League\Flysystem\StorageAttributes;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\PruneCopyPhotos;
use SpeedPuzzling\Web\Services\DeleteUnreferencedStoredFiles;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use SpeedPuzzling\Web\Value\ListingPhotoLimits;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Objects that no row references any more (GetStoredFileReferences knows `copy_photo.path`,
 * `copy_photo.thumbnail_path` and `sell_swap_list_item_photo.path`):
 * - private photos under `private/copies/`: of removed items and collections (their rows cascade), of a removal whose
 *   after-commit delete failed, of a save that rolled back after its write;
 * - public listing photos (`players/<id>/listing-*.jpg`, ListingPhotoLimits::isListingPhotoPath() - the rest of a
 *   player's public directory is never touched): rows gone by a database cascade (their private photo's item or
 *   collection removed), a publish whose commit failed after the copy.
 * Only objects older than KEEP_HOURS - an object is written before its row commits.
 *
 * The listing is walked in batches of BATCH_SIZE keys, one reference statement per batch (no transaction - the message
 * is HandledOutsideTransaction).
 */
#[AsMessageHandler]
readonly final class PruneCopyPhotosHandler
{
    public const int KEEP_HOURS = 24;
    private const int BATCH_SIZE = 500;

    public function __construct(
        private Filesystem $filesystem,
        private DeleteUnreferencedStoredFiles $deleteUnreferencedStoredFiles,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return int objects deleted
     */
    public function __invoke(PruneCopyPhotos $message): int
    {
        $cutoff = $this->clock->now()->modify('-' . self::KEEP_HOURS . ' hours')->getTimestamp();
        $deleted = 0;
        $batch = [];

        foreach ($this->candidates($cutoff) as $path) {
            $batch[] = $path;

            if (count($batch) >= self::BATCH_SIZE) {
                $deleted += count(($this->deleteUnreferencedStoredFiles)($batch));
                $batch = [];
            }
        }

        if ($batch !== []) {
            $deleted += count(($this->deleteUnreferencedStoredFiles)($batch));
        }

        return $deleted;
    }

    /**
     * @return iterable<string>
     */
    private function candidates(int $cutoff): iterable
    {
        $old = static fn (StorageAttributes $attributes): bool => $attributes->isFile()
            && ($attributes->lastModified() ?? PHP_INT_MAX) < $cutoff;

        foreach ($this->filesystem->listContents(CopyPhotoLimits::STORAGE_PREFIX, true)->filter($old) as $file) {
            yield $file->path();
        }

        foreach ($this->filesystem->listContents(ListingPhotoLimits::PUBLIC_PREFIX, true)->filter($old) as $file) {
            if (ListingPhotoLimits::isListingPhotoPath($file->path())) {
                yield $file->path();
            }
        }
    }
}
