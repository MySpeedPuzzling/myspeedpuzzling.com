<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\ClientDevice;
use SpeedPuzzling\Web\Value\Platform;

/**
 * Deliberately unrouted (sync): dispatched at kernel.terminate after the
 * response is sent, so the insert costs the user nothing either way. The
 * dispatching subscriber swallows failures - activity tracking must never
 * surface to the request.
 */
readonly final class RecordPlayerActivity
{
    public function __construct(
        public string $userId,
        public Platform $platform = Platform::Web,
        // What the website was open on - null is not known
        public null|ClientDevice $device = null,
        // The app's version with its build, `1.0.0 (1421)`
        public null|string $appVersion = null,
    ) {
    }
}
