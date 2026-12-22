<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use League\Flysystem\Filesystem;
use League\Flysystem\StorageAttributes;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\DeleteUnofficialResults;
use SpeedPuzzling\Web\Message\KeepUnofficialResultsLikeOfficialOnes;
use SpeedPuzzling\Web\Message\PruneUnofficialResults;
use SpeedPuzzling\Web\Query\GetUnofficialRoundResults;
use SpeedPuzzling\Web\Services\DeleteUnreferencedStoredFiles;
use SpeedPuzzling\Web\Services\UnofficialResults\UnofficialResultPhotos;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The retention of unofficial results (venue-parts.md §5 "Retention", Jan 2026-12-18 / 2026-12-20), outside any transaction:
 * 1. the rows never accepted that GetUnofficialRoundResults::expiredIds() names go with DeleteUnofficialResults (one
 *    transaction, photos after its commit);
 * 2. the accepted ones of the same age stay like official results: keptToTrimIds() → KeepUnofficialResultsLikeOfficialOnes
 *    drops their note, photo and browser key (photos after its commit);
 * 3. every object under UnofficialResultPhotos::DIRECTORY older than KEEP_HOURS that no row references is deleted
 *    (DeleteUnreferencedStoredFiles, GetStoredFileReferences knows `round_unofficial_result.photo_path`): photos of rows
 *    gone by a database cascade (a round or an event deleted), of a send whose process died between the upload and the
 *    row, of a best-effort delete that failed. An object is written before its row commits - hence the age.
 */
#[AsMessageHandler]
readonly final class PruneUnofficialResultsHandler
{
    public const int KEEP_HOURS = 24;
    private const int BATCH_SIZE = 500;

    public function __construct(
        private GetUnofficialRoundResults $getUnofficialRoundResults,
        private Filesystem $filesystem,
        private DeleteUnreferencedStoredFiles $deleteUnreferencedStoredFiles,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{rows: int, kept: int, objects: int}
     */
    public function __invoke(PruneUnofficialResults $message): array
    {
        $now = $this->clock->now();
        $rows = 0;
        $kept = 0;
        $expired = $this->getUnofficialRoundResults->expiredIds($now);

        if ($expired !== []) {
            $handled = $this->messageBus->dispatch(new DeleteUnofficialResults($expired))->last(HandledStamp::class);
            $rows = $handled !== null && is_int($handled->getResult()) ? $handled->getResult() : 0;
        }

        $toTrim = $this->getUnofficialRoundResults->keptToTrimIds($now);

        if ($toTrim !== []) {
            $handled = $this->messageBus->dispatch(new KeepUnofficialResultsLikeOfficialOnes($toTrim))->last(HandledStamp::class);
            $kept = $handled !== null && is_int($handled->getResult()) ? $handled->getResult() : 0;
        }

        $cutoff = $now->modify('-' . self::KEEP_HOURS . ' hours')->getTimestamp();
        $old = static fn (StorageAttributes $attributes): bool => $attributes->isFile()
            && ($attributes->lastModified() ?? PHP_INT_MAX) < $cutoff;
        $objects = 0;
        $batch = [];

        foreach ($this->filesystem->listContents(UnofficialResultPhotos::DIRECTORY, true)->filter($old) as $file) {
            $batch[] = $file->path();

            if (count($batch) >= self::BATCH_SIZE) {
                $objects += count(($this->deleteUnreferencedStoredFiles)($batch));
                $batch = [];
            }
        }

        if ($batch !== []) {
            $objects += count(($this->deleteUnreferencedStoredFiles)($batch));
        }

        return ['rows' => $rows, 'kept' => $kept, 'objects' => $objects];
    }
}
