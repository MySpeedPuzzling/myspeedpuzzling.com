<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where a push device's token comes from: APNs for the iOS app, FCM for the Android app
 * (docs/features/mobile-apps/push-notifications.md).
 */
enum PushPlatform: string
{
    case Ios = 'ios';
    case Android = 'android';
}
