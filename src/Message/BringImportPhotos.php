<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The player asks for the photos their file links to (docs/features/data-import/photos.md): kept on the import, so the photos
 * of rows added later come too, and the work is queued. Pressed again it takes up what did not work.
 */
readonly final class BringImportPhotos
{
    public function __construct(
        public string $importId,
        public string $playerId,
    ) {
    }
}
