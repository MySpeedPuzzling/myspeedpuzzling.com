<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Recomputes the puzzle database's "popular now" entries (week, month, strips) and overwrites them in the cache
 * (docs/features/puzzle-overview/popular-puzzles.md). Dispatched by `myspeedpuzzling:refresh-popular-puzzles` every 10
 * minutes. It writes nothing to the database - no transaction is held open across its statements.
 */
readonly final class RefreshPopularPuzzles implements HandledOutsideTransaction
{
}
