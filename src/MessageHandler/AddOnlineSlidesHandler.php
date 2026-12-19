<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\OnlineStageRefused;
use SpeedPuzzling\Web\Message\AddOnlineSlides;
use SpeedPuzzling\Web\Message\RecordOnlineSlides;
use SpeedPuzzling\Web\Services\Stage\OnlineSlideFiles;
use SpeedPuzzling\Web\Value\StageRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * New slides (docs/features/online-competitions/venue-parts.md §3), outside any transaction (AddOnlineSlides is
 * HandledOutsideTransaction), the shape of SendUnofficialResultHandler:
 * 1. every picture is checked, converted to a plain JPEG and written (OnlineSlideFiles::store()) - the slow part,
 *    without the stage's lock and without a transaction: no picture is ever decoded under a lock;
 * 2. RecordOnlineSlides writes the rows under StageLock, in its own transaction;
 * 3. when anything throws - an unreadable picture, the limit, the commit - every file written in 1. is deleted again
 *    and the exception goes on: no file stays that no row holds (a process dying in between leaves one: the daily
 *    PruneOnlineSlides sweeps it).
 */
#[AsMessageHandler]
readonly final class AddOnlineSlidesHandler
{
    public function __construct(
        private OnlineSlideFiles $files,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws OnlineStageRefused
     */
    public function __invoke(AddOnlineSlides $message): void
    {
        if (count($message->files) !== count($message->slideIds)) {
            throw new OnlineStageRefused(StageRefusal::SlideUnreadable);
        }

        $stored = [];

        try {
            foreach ($message->files as $index => $file) {
                $stored[] = ['id' => $message->slideIds[$index], ...$this->files->store($message->competitionId, $file)];
            }

            $this->messageBus->dispatch(new RecordOnlineSlides($message->competitionId, $message->playerId, $stored));
        } catch (\Throwable $notRecorded) {
            $this->files->delete(array_map(static fn (array $slide): string => $slide['path'], $stored));

            // The record's own refusal (the limit) is this message's refusal - not wrapped twice
            if ($notRecorded instanceof HandlerFailedException && $notRecorded->getPrevious() instanceof OnlineStageRefused) {
                throw $notRecorded->getPrevious();
            }

            throw $notRecorded;
        }
    }
}
