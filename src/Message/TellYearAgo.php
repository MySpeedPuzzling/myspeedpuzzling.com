<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * "A year ago today you finished Harbour lights" (docs/features/quiet-notices.md). Part of the reminders' job, every five minutes.
 *
 * Reads the results of everybody asked, seconds with thousands of them: outside a transaction and in portions, each written by a
 * message of its own (TellPortionOfYearAgo).
 */
readonly final class TellYearAgo implements HandledOutsideTransaction
{
}
