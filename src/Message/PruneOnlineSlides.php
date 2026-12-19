<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * The daily clean-up of the stage's slides (venue-parts.md §3 "Data": deleted 30 days after the event) -
 * `myspeedpuzzling:prune-online-slides`. Outside a transaction: it deletes files in object storage.
 */
readonly final class PruneOnlineSlides implements HandledOutsideTransaction
{
    public function __construct(
        public int $days = 30,
    ) {
    }
}
