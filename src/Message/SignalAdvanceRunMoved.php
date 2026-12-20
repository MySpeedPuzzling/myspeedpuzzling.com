<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * A solve recorded in advance is about to begin (`cameraGoes`: the code is shown), began, was sent or was dropped, also with a deleted account
 * (docs/features/online-competitions/venue-parts.md §7 "The camera"): what it says about its person - filming now, the live round theirs to
 * solve, their camera for the hosts only - is read again in every event of theirs. With `cameraGoes` a camera of theirs that is on goes off as
 * by their own tap (so only their tap brings it back) and they are off the air in a studio; the open pages are told only then - without one
 * nothing is published, the moment alone would say that somebody is recording.
 *
 * Dispatched with DispatchAfterCurrentBusStamp: handled after the change committed. Never fails the change: what could not be
 * switched off is tried again on the queue (`again`), where a failure is Messenger's - retried, then in the failed queue for
 * somebody to see. Each camera is its own commit (HandledOutsideTransaction). Whom the rule does not hold off any more keeps
 * their camera, however late this comes. AdvanceCameraOff sends it wherever somebody comes under the rule later.
 */
readonly final class SignalAdvanceRunMoved implements HandledOutsideTransaction
{
    public function __construct(
        public string $runId,
        public bool $cameraGoes = false,
        public bool $again = false,
    ) {
    }
}
