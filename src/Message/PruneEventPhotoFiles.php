<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Event photo objects older than a day that no row references (docs/features/galleries.md §4.2) - the leftovers of a
 * crash between the write and its row, of a clean-up that did not run. Walks object storage, so no transaction is held
 * around it. Its daily cron on lily comes with the uploads (E2).
 */
readonly final class PruneEventPhotoFiles implements HandledOutsideTransaction
{
}
