<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A host adds pictures to the event's slides (venue-parts.md §3 "Showing something to everybody"), checked by the caller
 * (OnlineSlideFiles::isAcceptable()). Handled outside any transaction: every picture is converted and stored first,
 * without the lock (AddOnlineSlidesHandler), then RecordOnlineSlides writes the rows under StageLock. `slideIds` - one
 * per file, made by the caller - keep a repeated send from adding a slide twice.
 */
readonly final class AddOnlineSlides implements HandledOutsideTransaction
{
    /**
     * @param list<UploadedFile> $files
     * @param list<string> $slideIds
     */
    public function __construct(
        public string $competitionId,
        public string $playerId,
        public array $files,
        public array $slideIds,
    ) {
    }
}
