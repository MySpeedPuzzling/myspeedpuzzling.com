<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * The precise release of a hidden result (docs/features/hidden-results.md §5): queued on `async` with a DelayStamp up
 * to $dueAt whenever a row is saved or its moment changes. Due → ReleaseHiddenResult; a round moved later → the row
 * follows it with a new message, but only when this one is the row's live message ($dueAt = its `release_at`) - an
 * older one is dropped. The sweep `myspeedpuzzling:release-hidden-results` is the safety net.
 */
readonly final class ReleaseHiddenResultWhenDue implements HandledOutsideTransaction
{
    public function __construct(
        public string $hiddenResultId,
        public DateTimeImmutable $dueAt,
    ) {
    }
}
