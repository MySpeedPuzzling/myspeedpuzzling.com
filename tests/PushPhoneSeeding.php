<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use SpeedPuzzling\Web\Message\RegisterPushDevice;
use SpeedPuzzling\Web\Value\PushEnvironment;
use SpeedPuzzling\Web\Value\PushPlatform;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A phone that receives notifications: only then do the settings have the phone's switches
 */
trait PushPhoneSeeding
{
    private static function seedPhone(string $playerId): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RegisterPushDevice(
            playerId: $playerId,
            installationId: 'install-' . $playerId,
            platform: PushPlatform::Ios,
            token: str_repeat('ab', 32),
            environment: PushEnvironment::Sandbox,
            appVersion: '1.4.0',
        ));
    }
}
