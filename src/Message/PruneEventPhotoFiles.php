<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Event photo objects older than a day that no row references (docs/features/galleries.md §4.2) - the leftovers of a
 * crash between the write and its row, of a clean-up that did not run. Walks object storage, so no transaction is held
 * around it. Daily: `myspeedpuzzling:prune-event-photo-files` (PruneEventPhotoFilesCommand, lily cron).
 */
readonly final class PruneEventPhotoFiles implements HandledOutsideTransaction
{
}
