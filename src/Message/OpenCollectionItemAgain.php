<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Open again" in the Done section: back on the list.
 */
readonly final class OpenCollectionItemAgain
{
    public function __construct(
        public string $collectionItemId,
        public string $playerId,
    ) {
    }
}
