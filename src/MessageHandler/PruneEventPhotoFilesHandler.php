<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use League\Flysystem\Filesystem;
use League\Flysystem\StorageAttributes;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\PruneEventPhotoFiles;
use SpeedPuzzling\Web\Services\DeleteUnreferencedStoredFiles;
use SpeedPuzzling\Web\Value\EventPhotoLimits;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Event photo objects (EventPhotoLimits::isEventPhotoPath() - the logos under `competitions/` are never touched) that no
 * row references (GetStoredFileReferences knows `event_photo.path`), older than KEEP_HOURS: an object is written before
 * its row commits. The PruneCopyPhotosHandler pattern: walked in batches of BATCH_SIZE keys, one reference statement
 * per batch, no transaction (HandledOutsideTransaction).
 */
#[AsMessageHandler]
readonly final class PruneEventPhotoFilesHandler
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
    public function __invoke(PruneEventPhotoFiles $message): int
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

        foreach ($this->filesystem->listContents(rtrim(EventPhotoLimits::STORAGE_ROOT, '/'), true)->filter($old) as $file) {
            if (EventPhotoLimits::isEventPhotoPath($file->path())) {
                yield $file->path();
            }
        }
    }
}
