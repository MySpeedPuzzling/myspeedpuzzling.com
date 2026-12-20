<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use League\Flysystem\Filesystem;
use League\Flysystem\StorageAttributes;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\DeleteOnlineSlidesOfCompetitions;
use SpeedPuzzling\Web\Message\PruneOnlineSlides;
use SpeedPuzzling\Web\Query\GetExpiredOnlineSlides;
use SpeedPuzzling\Web\Services\DeleteUnreferencedStoredFiles;
use SpeedPuzzling\Web\Services\Stage\OnlineSlideFiles;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The retention of the stage's slides (venue-parts.md §3 "Data": deleted 30 days after the event), outside any
 * transaction, the shape of PruneUnofficialResultsHandler:
 * 1. the slides and stages of events that ended `days` ago (GetExpiredOnlineSlides) go with
 *    DeleteOnlineSlidesOfCompetitions (one transaction);
 * 2. every file under OnlineSlideFiles::DIRECTORY older than KEEP_HOURS that no row references is deleted
 *    (DeleteUnreferencedStoredFiles, GetStoredFileReferences knows `online_slide.path`): the files of step 1, of a slide
 *    a host deleted, of an event deleted (cascade), of an upload whose process died between the file and the row.
 *    A file is written before its row commits - hence the age.
 */
#[AsMessageHandler]
readonly final class PruneOnlineSlidesHandler
{
    public const int KEEP_HOURS = 24;
    private const int BATCH_SIZE = 500;

    public function __construct(
        private GetExpiredOnlineSlides $getExpiredOnlineSlides,
        private Filesystem $filesystem,
        private DeleteUnreferencedStoredFiles $deleteUnreferencedStoredFiles,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{slides: int, files: int}
     */
    public function __invoke(PruneOnlineSlides $message): array
    {
        $now = $this->clock->now();
        $slides = 0;
        $expired = $this->getExpiredOnlineSlides->competitionIds($now->modify('-' . max(1, $message->days) . ' days'));

        if ($expired !== []) {
            $handled = $this->messageBus->dispatch(new DeleteOnlineSlidesOfCompetitions($expired))->last(HandledStamp::class);
            $slides = $handled !== null && is_int($handled->getResult()) ? $handled->getResult() : 0;
        }

        $cutoff = $now->modify('-' . self::KEEP_HOURS . ' hours')->getTimestamp();
        $old = static fn (StorageAttributes $attributes): bool => $attributes->isFile()
            && ($attributes->lastModified() ?? PHP_INT_MAX) < $cutoff;
        $files = 0;
        $batch = [];

        foreach ($this->filesystem->listContents(OnlineSlideFiles::DIRECTORY, true)->filter($old) as $file) {
            $batch[] = $file->path();

            if (count($batch) >= self::BATCH_SIZE) {
                $files += count(($this->deleteUnreferencedStoredFiles)($batch));
                $batch = [];
            }
        }

        if ($batch !== []) {
            $files += count(($this->deleteUnreferencedStoredFiles)($batch));
        }

        return ['slides' => $slides, 'files' => $files];
    }
}
