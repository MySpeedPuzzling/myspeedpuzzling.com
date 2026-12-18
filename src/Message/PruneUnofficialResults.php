<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Daily (myspeedpuzzling:prune-unofficial-results, venue-parts.md §5 "Retention"): unofficial results and their photos
 * GetUnofficialRoundResults::RETENTION_DAYS after the round's window closed, then every photo object no row references
 * (rows gone with their round or event by a database cascade, a send whose process died after the upload). Walks object
 * storage, so no transaction is held around it.
 */
readonly final class PruneUnofficialResults implements HandledOutsideTransaction
{
}
