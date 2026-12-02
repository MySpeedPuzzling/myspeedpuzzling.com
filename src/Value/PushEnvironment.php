<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Which APNs endpoint knows the token: a Debug (Xcode, simulator) build gets sandbox tokens, a TestFlight / App Store
 * build production ones. Android tokens are always Production (FCM has one endpoint).
 */
enum PushEnvironment: string
{
    case Sandbox = 'sandbox';
    case Production = 'production';
}
