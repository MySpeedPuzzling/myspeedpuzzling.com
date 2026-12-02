<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * APNs or FCM said the token is dead (the app was uninstalled, notifications revoked for good, a token of another app).
 * Removed only while the device still has that token - the app may have registered a fresh one in the meantime.
 */
readonly final class RemovePushDevice
{
    public function __construct(
        public string $deviceId,
        public string $token,
    ) {
    }
}
