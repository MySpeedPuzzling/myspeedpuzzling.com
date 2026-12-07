<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Daily (myspeedpuzzling:prune-copy-photos): objects under `private/copies/` older than a day that no row references
 * - photos of removed items or collections (the rows cascade), of saves that rolled back. Walks object storage, so no
 * transaction is held around it.
 */
readonly final class PruneCopyPhotos implements HandledOutsideTransaction
{
}
