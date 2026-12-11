<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PuzzleQaNotWritable;
use SpeedPuzzling\Web\Message\DeletePuzzleQaEntry;
use SpeedPuzzling\Web\Repository\PuzzleQaEntryRepository;
use SpeedPuzzling\Web\Value\PuzzleQaDeletedBy;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The author deletes their own question, answer or tip - any time, a soft delete (D-delete: nobody but the author and
 * admins deletes an entry; the asker cannot delete answers to their question)
 */
#[AsMessageHandler]
readonly final class DeletePuzzleQaEntryHandler
{
    public function __construct(
        private PuzzleQaEntryRepository $puzzleQaEntryRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(DeletePuzzleQaEntry $message): void
    {
        $entry = $this->puzzleQaEntryRepository->get($message->entryId);

        if ($entry->isWrittenBy($message->playerId) === false) {
            throw new PuzzleQaNotWritable();
        }

        $entry->delete(PuzzleQaDeletedBy::Author, $this->clock->now());
    }
}
