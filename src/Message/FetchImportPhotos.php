<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * A turn of bringing an import's photos to its results (docs/features/data-import/photos.md), on the `imports` queue: a few
 * photos, then the message sends itself again - other players' imports take their turns in between. Driven by the rows
 * alone (`photo` = null: not tried), so sent twice or delivered again it brings nothing twice.
 */
readonly final class FetchImportPhotos implements HandledOutsideTransaction, SerializedByLock
{
    public function __construct(
        public string $importId,
    ) {
    }

    public function lockKey(): string
    {
        return 'import-photos-' . strtolower($this->importId);
    }
}
