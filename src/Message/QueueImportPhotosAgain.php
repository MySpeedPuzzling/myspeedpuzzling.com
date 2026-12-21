<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The safety net's word for an import whose photos stand still (docs/features/data-import/photos.md): stamped, so its next
 * runs leave it alone for a quarter of an hour, and queued. Not routed: handled at once.
 */
readonly final class QueueImportPhotosAgain
{
    public function __construct(
        public string $importId,
    ) {
    }
}
