<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Push;

enum PushDeliveryResult
{
    case Delivered;
    // The token will never work again - the device row goes
    case DeadToken;
    // The provider is busy or the network failed - worth another try
    case Transient;
    // Our side is wrong (key, project, payload) - a person must look; no retry helps
    case Refused;
    // No credentials for this platform here (local, CI, a sandbox without them) - nothing was sent
    case NotConfigured;
}
