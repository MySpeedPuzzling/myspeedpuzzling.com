<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * "Remove" on the moderation page (venue-parts.md §4 "Moderation", block 6): **by person** - every participant row of
 * the same player in the event (a guest: their row) loses their microphone and hand in the lounge of `scope`.
 * - `forRestOfEvent` false = "Only take out": out of the video rooms now (the controller, outside the transaction), they
 *   may come back;
 * - true = "Take out for the rest of the event": a LiveVideoBan of the player (or the guest's row) - no key, no chat, no
 *   voice for the rest of the event.
 * It never touches the round: their clock, Done and result go on. The handler answers the participant ids it took out.
 * Logged; under the lounge's lock.
 */
readonly final class TakePersonOutOfVenue implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $participantId,
        public bool $forRestOfEvent,
        public string $hostPlayerId,
        public string $banId,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
