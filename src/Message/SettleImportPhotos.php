<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Nothing is left to bring of an import's photos (FetchImportPhotos): the safety net does not look at it any more.
 */
readonly final class SettleImportPhotos
{
    public function __construct(
        public string $importId,
    ) {
    }
}
