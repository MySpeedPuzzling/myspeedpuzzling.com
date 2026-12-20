<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Deletes the lounge microphones that a round's near or past start switched off for good (LoungeAccess::countingAmong()),
 * on every lounge day of the event - sent before the round's clock is called off, moved or reset, which would leave no trace
 * of that start (RoundStopwatchLiveUpdates::clockWillMove()).
 *
 * Without the lounge's lock on purpose: a clock action never waits for a lounge where 150 people ask at once. Nobody else
 * writes these rows but to delete them - whoever they belong to is refused until their Done.
 */
readonly final class DropVoicesOfBeforeTheRound
{
    public function __construct(
        public string $competitionId,
    ) {
    }
}
