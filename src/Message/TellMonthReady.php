<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * "Your December is ready" (docs/features/quiet-notices.md). Part of the reminders' job, every five minutes.
 *
 * Asks about each person who said yes: outside a transaction and in portions, each written by a message of its own
 * (TellPortionOfMonthReady).
 */
readonly final class TellMonthReady implements HandledOutsideTransaction
{
}
