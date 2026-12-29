<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\DeleteObsoletePuzzleImage;
use SpeedPuzzling\Web\Query\GetPuzzleRecord;
use SpeedPuzzling\Web\Query\GetStoredFileReferences;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Asks only what a row shows now, on purpose never what the history names (neededByHistoryAmong()): a moderator's edit or
 * a merge written down before the puzzle became secret must not keep its picture reachable under the guessable name.
 *
 * A storage problem never fails this handler: the rename is committed already, a stray object is only logged.
 */
#[AsMessageHandler]
readonly final class DeleteObsoletePuzzleImageHandler
{
    public function __construct(
        private Filesystem $filesystem,
        private GetStoredFileReferences $getStoredFileReferences,
        private LoggerInterface $logger,
        private GetPuzzleRecord $getPuzzleRecord,
    ) {
    }

    public function __invoke(DeleteObsoletePuzzleImage $message): void
    {
        if ($this->getStoredFileReferences->referencedAmong([$message->path]) !== []) {
            // The rename did not commit after all - the puzzle still has this picture, nothing to do
            if ($this->getPuzzleRecord->byId($message->puzzleId)?->image === $message->path) {
                $this->logger->info('Old picture of a secret puzzle kept - the rename did not commit', [
                    'puzzle_id' => $message->puzzleId,
                    'path' => $message->path,
                ]);

                return;
            }

            // Still referenced elsewhere: another puzzle has the same file (its change requests followed to the new name -
            // SecretPuzzleHides). The guessable name stays reachable - a person gives that puzzle a file of its own, then
            // deletes the object
            $this->logger->warning('Old guessable picture of a secret puzzle kept - still referenced elsewhere', [
                'puzzle_id' => $message->puzzleId,
                'path' => $message->path,
            ]);

            return;
        }

        try {
            $this->filesystem->delete($message->path);
        } catch (FilesystemException $exception) {
            $this->logger->warning('Old picture of a secret puzzle could not be deleted', [
                'puzzle_id' => $message->puzzleId,
                'path' => $message->path,
                'exception' => $exception,
            ]);
        }
    }
}
