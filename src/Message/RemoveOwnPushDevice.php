<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Remove" next to a phone on the Push notifications page: that phone stops getting the player's pushes.
 */
readonly final class RemoveOwnPushDevice
{
    public function __construct(
        public string $playerId,
        public string $deviceId,
    ) {
    }
}
