<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The player signed out in the app: its installation stops getting their pushes (PushDeviceSignOutSubscriber).
 */
readonly final class SignOutPushDevice
{
    public function __construct(
        public string $playerId,
        public string $installationId,
    ) {
    }
}
