<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\OnlineStageRefused;
use SpeedPuzzling\Web\Message\AddOnlineSlides;
use SpeedPuzzling\Web\Message\RecordOnlineSlides;
use SpeedPuzzling\Web\Repository\OnlineSlideRepository;
use SpeedPuzzling\Web\Services\Stage\OnlineSlideFiles;
use SpeedPuzzling\Web\Value\StageRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * New slides (docs/features/online-competitions/venue-parts.md §3), outside any transaction (AddOnlineSlides is
 * HandledOutsideTransaction), the shape of SendUnofficialResultHandler:
 * 1. every picture is checked, converted to a plain JPEG and written (OnlineSlideFiles::store()) - the slow part,
 *    without the stage's lock and without a transaction: no picture is ever decoded under a lock. An id the event has
 *    already (a resend) is not stored at all; an id of another event's slide is refused before anything is stored;
 * 2. RecordOnlineSlides writes the rows under StageLock, in its own transaction, and answers the files of those rows -
 *    every other file stored (an id recorded meanwhile by another request) is deleted at once;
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
        private OnlineSlideRepository $onlineSlideRepository,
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
                $id = strtolower($message->slideIds[$index]);
                $owner = $this->onlineSlideRepository->byId($id);

                if ($owner !== null && strtolower($owner->competition->id->toString()) !== strtolower($message->competitionId)) {
                    throw new OnlineStageRefused(StageRefusal::SlideNotAdded);
                }

                // A resend of a slide the event has, or the same id twice: nothing to store
                if ($owner !== null || in_array($id, array_column($stored, 'id'), true)) {
                    continue;
                }

                $stored[] = ['id' => $id, ...$this->files->store($message->competitionId, $file)];
            }

            if ($stored === []) {
                return;
            }

            $kept = $this->messageBus->dispatch(new RecordOnlineSlides($message->competitionId, $message->playerId, $stored))
                ->last(HandledStamp::class)?->getResult();
        } catch (\Throwable $notRecorded) {
            $this->files->delete(array_map(static fn (array $slide): string => $slide['path'], $stored));

            // The record's own refusal (the limit) is this message's refusal - not wrapped twice
            if ($notRecorded instanceof HandlerFailedException && $notRecorded->getPrevious() instanceof OnlineStageRefused) {
                throw $notRecorded->getPrevious();
            }

            throw $notRecorded;
        }

        // Committed. An id another request recorded meanwhile was skipped: a row holds that request's file, this one
        // goes now (outside the try - a failed delete must never take the files of the rows just written)
        $kept = is_array($kept) ? array_filter($kept, is_string(...)) : [];
        $this->files->delete(array_values(array_diff(array_column($stored, 'path'), $kept)));
    }
}
