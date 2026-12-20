<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A solve recorded in advance began, was sent or was dropped, also with a deleted account (docs/features/online-competitions/venue-parts.md §7 "The
 * lounge"): whether its person is filming now, and whether the live round is theirs to solve, is read again - in every event of theirs. The open
 * pages are told only when a lounge shows their camera - it goes or comes back for everybody to see then; without one
 * nothing is published, the moment alone would say that somebody is recording.
 *
 * Dispatched with DispatchAfterCurrentBusStamp: handled after the change committed. Never fails the change.
 */
readonly final class SignalAdvanceRunMoved
{
    public function __construct(
        public string $runId,
    ) {
    }
}
