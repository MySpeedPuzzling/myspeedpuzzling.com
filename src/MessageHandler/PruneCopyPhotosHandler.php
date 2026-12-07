<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use League\Flysystem\Filesystem;
use League\Flysystem\StorageAttributes;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\PruneCopyPhotos;
use SpeedPuzzling\Web\Services\DeleteUnreferencedStoredFiles;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Objects under `private/copies/` that no row references any more (GetStoredFileReferences knows `copy_photo.path`,
 * `copy_photo.thumbnail_path` and `sell_swap_list_item_photo.path`): photos of removed items and collections (their
 * rows cascade), of a removal whose after-commit delete failed, of a save that rolled back after its write. Only objects
 * older than KEEP_HOURS - an object is written before its row commits.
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

        $listing = $this->filesystem->listContents(CopyPhotoLimits::STORAGE_PREFIX, true)
            ->filter(static fn (StorageAttributes $attributes): bool => $attributes->isFile())
            ->filter(static fn (StorageAttributes $attributes): bool => ($attributes->lastModified() ?? PHP_INT_MAX) < $cutoff);

        foreach ($listing as $file) {
            $batch[] = $file->path();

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
}
